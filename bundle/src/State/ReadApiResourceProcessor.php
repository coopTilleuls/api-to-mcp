<?php

declare(strict_types=1);

namespace ApiToMcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiToMcp\ApiResource\ReadApiResource;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\JsonLd\Vocab;
use ApiToMcp\Mcp\AffordanceStore;
use ApiToMcp\Mcp\ApiDocumentation;
use ApiToMcp\Mcp\DiscoveryMode;
use ApiToMcp\Mcp\DiscoveryModeResolver;
use ApiToMcp\Mcp\DynamicToolRegistry;
use ApiToMcp\Mcp\HydraDocumentation;
use ApiToMcp\Mcp\HydraResponseParser;
use ApiToMcp\Mcp\ResourceDescriber;
use ApiToMcp\Mcp\StoredAffordance;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Notification\ToolListChangedNotification;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @implements ProcessorInterface<ReadApiResource, CallToolResult>
 */
final class ReadApiResourceProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly HttpClientInterface $upstreamClient,
        private readonly Expander $expander,
        private readonly HydraResponseParser $parser,
        private readonly DynamicToolRegistry $dynamicToolRegistry,
        private readonly AffordanceStore $affordanceStore,
        private readonly LoggerInterface $logger,
        private readonly DiscoveryModeResolver $modeResolver,
        private readonly ResourceDescriber $describer,
        private readonly ApiDocumentation $documentation,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        $session = $context['mcp_session'];
        $uri = $data->uri;
        $this->logger->info('Reading API resource', ['uri' => $uri]);

        $mode = $this->modeResolver->current();
        if (DiscoveryMode::Static === $mode) {
            return $this->describe($uri);
        }

        try {
            $response = $this->upstreamClient->request('GET', $uri);
            $content = $response->getContent();
            $compactJsonLd = json_decode($content, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch API resource', ['uri' => $uri, 'error' => $e->getMessage()]);

            return CallToolResult::error([
                new TextContent("Error fetching {$uri}: {$e->getMessage()}"),
            ]);
        }

        if (!$compactJsonLd instanceof \stdClass) {
            return new CallToolResult([new TextContent($content)]);
        }

        // Expand JSON-LD to canonical form with full IRIs
        // Clone because sweetrdf/json-ld mutates the input stdClass (strips @context)
        try {
            $expanded = $this->expander->expand(clone $compactJsonLd);
        } catch (\Throwable $e) {
            $this->logger->warning('JSON-LD expansion failed, skipping affordance discovery', ['uri' => $uri, 'error' => $e->getMessage()]);
            $expanded = new JsonLdDocument([]);
        }

        if (\in_array($mode, [DiscoveryMode::Groups, DiscoveryMode::Flat], true)) {
            return new CallToolResult([new TextContent($content)]);
        }

        $affordances = [];
        $entrypointLinks = $this->affordanceStore->getEntrypointLinks($session);

        if ($this->isEntrypoint($compactJsonLd)) {
            // Phase 1: cache docs.jsonld URL and the entrypoint links — no tool registration
            $this->cacheDocsUrl($session, $response);
            $entrypointLinks = $this->parser->entrypointLinks($compactJsonLd);
            $this->affordanceStore->saveEntrypointLinks($session, $entrypointLinks);
        } elseif ($this->isCollection($expanded)) {
            // Phase 2: collection visit — discover CRUD tools for the managed class
            $docsUrl = $this->affordanceStore->getDocsUrl($session) ?? ApiDocumentation::linkedFrom($response);
            $docs = null === $docsUrl ? null : $this->documentation->forUrl($docsUrl);
            $entrypointLinks ??= $this->fetchEntrypointLinks($session, $docs);
            $affordances = $this->discoverFromCollection($expanded, $compactJsonLd, $docs, $entrypointLinks ?? []);
        }

        // Discover inline affordances (hydra:search, hydra:operation) — always
        if (!$expanded->isEmpty()) {
            $inline = $this->parser->extractAffordances($expanded, $compactJsonLd, $entrypointLinks ?? []);
            $affordances = array_merge($affordances, $inline);
        }

        $newToolsRegistered = false;

        foreach ($affordances as $affordance) {
            if ($this->dynamicToolRegistry->registerAffordance($affordance, $session)) {
                $this->logger->info('Registered dynamic tool', ['name' => $affordance->name, 'type' => $affordance->type]);
                $newToolsRegistered = true;
            }
        }

        if ($newToolsRegistered) {
            new ClientGateway($session)->notify(new ToolListChangedNotification());
        }

        return new CallToolResult(
            [new TextContent($content)],
        );
    }

    private function describe(string $uri): CallToolResult
    {
        try {
            $described = $this->describer->describe($uri)->toArray();
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch API resource', ['uri' => $uri, 'error' => $e->getMessage()]);

            $status = $e instanceof ClientExceptionInterface ? "HTTP {$e->getCode()} from the API: " : '';

            return CallToolResult::error([new TextContent("Error fetching {$uri}: {$status}{$e->getMessage()}")]);
        }

        return new CallToolResult(
            [new TextContent(json_encode($described, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES))],
            structuredContent: $described,
        );
    }

    private function isEntrypoint(\stdClass $jsonLd): bool
    {
        $type = $jsonLd->{'@type'} ?? null;

        return 'Entrypoint' === $type || 'hydra:Entrypoint' === $type;
    }

    private function isCollection(JsonLdDocument $doc): bool
    {
        $types = $doc->first()?->types() ?? [];

        return \in_array(Vocab::COLLECTION, $types, true);
    }

    /**
     * Phase 1: Extract and cache the docs.jsonld URL from the Link header.
     */
    private function cacheDocsUrl(SessionInterface $session, ResponseInterface $response): void
    {
        $docsUrl = ApiDocumentation::linkedFrom($response);
        if (null === $docsUrl) {
            $this->logger->debug('No hydra:apiDocumentation Link header found on entrypoint.');

            return;
        }

        $this->logger->info('Cached docs.jsonld URL from entrypoint', ['url' => $docsUrl]);
        $this->affordanceStore->saveDocsUrl($session, $docsUrl);
    }

    /**
     * Phase 2: On collection visit, resolve the managed class and register typed CRUD tools.
     *
     * @param array<string, string> $entrypointLinks
     *
     * @return StoredAffordance[]
     */
    private function discoverFromCollection(JsonLdDocument $expanded, \stdClass $compactJsonLd, ?HydraDocumentation $docs, array $entrypointLinks): array
    {
        $managedClassId = $this->parser->resolveManagedClass($expanded, $compactJsonLd);
        if (null === $managedClassId) {
            $this->logger->debug('Could not resolve managed class for collection', ['uri' => $compactJsonLd->{'@id'} ?? '?']);

            return [];
        }

        $this->logger->info('Resolved managed class for collection', ['class' => $managedClassId]);

        if (null === $docs) {
            return [];
        }

        return $this->parser->extractClassOperations($docs, $managedClassId, $entrypointLinks);
    }

    /**
     * The entrypoint links, read from the entrypoint the documentation declares when it was not visited.
     *
     * @return array<string, string>|null
     */
    private function fetchEntrypointLinks(SessionInterface $session, ?HydraDocumentation $docs): ?array
    {
        $entrypoint = $docs?->entrypoint;
        if (null === $entrypoint) {
            return null;
        }

        try {
            $compact = json_decode($this->upstreamClient->request('GET', $entrypoint)->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to fetch the entrypoint', ['url' => $entrypoint, 'error' => $e->getMessage()]);

            return null;
        }

        if (!$compact instanceof \stdClass) {
            return null;
        }

        $links = $this->parser->entrypointLinks($compact);
        $this->affordanceStore->saveEntrypointLinks($session, $links);

        return $links;
    }
}
