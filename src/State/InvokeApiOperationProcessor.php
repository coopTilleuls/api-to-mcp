<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\InvokeApiOperation;
use App\Mcp\OperationDescription;
use App\Mcp\ResourceAction;
use App\Mcp\ResourceDescriber;
use Mcp\Capability\Discovery\SchemaValidator;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Re-describes the resource on every call, so only an operation or action it offers right now
 * is invoked, and its payload is validated against that operation's schema before going upstream.
 *
 * @implements ProcessorInterface<InvokeApiOperation, CallToolResult>
 */
final readonly class InvokeApiOperationProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'hydra.client')]
        private HttpClientInterface $hydraClient,
        private ResourceDescriber $describer,
        private LoggerInterface $logger,
        private SchemaValidator $validator = new SchemaValidator(),
    ) {
    }

    /**
     * @param InvokeApiOperation $data
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CallToolResult
    {
        if ((null === $data->method) === (null === $data->action)) {
            return self::error('Pass either method (one of the operations of the resource) or action (one of its actions), not both.');
        }

        try {
            $resource = $this->describer->describe($data->uri);
        } catch (\Throwable $e) {
            return self::error("Could not read {$data->uri} to resolve its operations: {$e->getMessage()}");
        }

        if (null !== $data->action) {
            $action = $resource->action($data->action);
            if (null === $action) {
                $available = implode(', ', array_map(static fn (ResourceAction $a): string => $a->name, array_filter($resource->actions, static fn (ResourceAction $a): bool => $a->available)));

                return self::error("{$data->action} is not an action {$data->uri} offers right now. Available actions: ".('' === $available ? 'none' : $available).'.');
            }

            if (null === $action->target || null === $action->method) {
                return self::error("{$action->name} is not available on {$data->uri} right now".(null === $action->reason ? '' : ": {$action->reason}"));
            }

            return $this->send($action->method, $action->target, "{$action->name} on {$data->uri}", $data->payload, $action->inputSchema, $action->encodingType, $action->queryParameters);
        }

        $method = strtoupper($data->method);
        $described = $resource->operation($method);
        if (null === $described) {
            $available = implode(', ', array_map(static fn (OperationDescription $o): string => $o->method, $resource->operations));

            return self::error("{$method} is not an operation of {$data->uri}. Available: ".('' === $available ? 'none' : $available).'.');
        }

        if ('GET' === $method) {
            return $this->read($data->uri, $data->payload, $described->inputSchema);
        }

        return $this->send($method, $data->uri, "{$method} {$data->uri}", $data->payload, $described->inputSchema, $described->encodingType, $described->queryParameters);
    }

    /**
     * A GET answers like read_api_resource: the links and actions of what it returns are needed to go on.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $inputSchema
     */
    private function read(string $uri, array $payload, array $inputSchema): CallToolResult
    {
        if (null !== $rejected = $this->rejected("GET {$uri}", $payload, $inputSchema)) {
            return $rejected;
        }

        $target = [] === $payload ? $uri : $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($payload, encoding_type: \PHP_QUERY_RFC3986);

        try {
            $described = $this->describer->describe($target)->toArray();
        } catch (\Throwable $e) {
            return self::error("GET {$target} failed: {$e->getMessage()}");
        }

        return new CallToolResult([new TextContent(json_encode($described, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES))], structuredContent: $described);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $inputSchema
     */
    private function rejected(string $label, array $payload, array $inputSchema): ?CallToolResult
    {
        $violations = $this->validator->validateAgainstJsonSchema([] === $payload ? new \stdClass() : $payload, $inputSchema);
        if ([] === $violations) {
            return null;
        }

        $lines = array_map(static fn (array $v): string => \sprintf('- %s: %s', '' === $v['pointer'] ? '/' : $v['pointer'], $v['message']), $violations);

        return self::error("Payload rejected for {$label}, nothing was sent upstream:\n".implode("\n", $lines));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $inputSchema
     * @param list<string>         $queryParameters
     */
    private function send(string $method, string $target, string $label, array $payload, array $inputSchema, ?string $encodingType = null, array $queryParameters = []): CallToolResult
    {
        if (null !== $rejected = $this->rejected($label, $payload, $inputSchema)) {
            return $rejected;
        }

        $this->logger->info('Invoking Hydra operation', ['uri' => $target, 'method' => $method]);

        try {
            $response = $this->hydraClient->request($method, $target, $this->requestOptions($method, $payload, $encodingType, $queryParameters));
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (\Throwable $e) {
            return self::error("{$label} failed: {$e->getMessage()}");
        }

        if ($status >= 400) {
            return self::error("{$label} answered HTTP {$status}:\n{$body}");
        }

        return new CallToolResult([new TextContent('' === $body ? "{$label} succeeded (HTTP {$status})." : $body)]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string>         $queryParameters members of the payload sent in the query string, the others being the body
     *
     * @return array<string, mixed>
     */
    private function requestOptions(string $method, array $payload, ?string $encodingType = null, array $queryParameters = []): array
    {
        if ('GET' === $method) {
            return ['query' => $payload];
        }

        $query = array_intersect_key($payload, array_flip($queryParameters));
        $body = array_diff_key($payload, $query);
        $options = [] === $query ? [] : ['query' => $query];

        // An operation taking query parameters may have no body at all: none is sent when nothing is left for it.
        if ('DELETE' === $method || ([] === $body && [] !== $queryParameters)) {
            return $options;
        }

        return $options + ['json' => $body, 'headers' => ['Content-Type' => $encodingType ?? ('PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json')]];
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }
}
