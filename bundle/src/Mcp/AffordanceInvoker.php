<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Runs a typed tool upstream: a search as GET with its query, an operation with its HTTP method and JSON-LD body.
 */
final readonly class AffordanceInvoker
{
    public function __construct(
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private HttpClientInterface $upstreamClient,
    ) {
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function invoke(StoredAffordance $config, array $arguments): CallToolResult
    {
        return match ($config->type) {
            'search' => $this->search($config, $arguments),
            'operation' => $this->operation($config, $arguments),
            default => throw new \RuntimeException(\sprintf('Unknown affordance type "%s".', $config->type)),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function search(StoredAffordance $config, array $arguments): CallToolResult
    {
        $query = [];
        foreach ($config->paramNames as $argument => $variable) {
            if (isset($arguments[$argument]) && '' !== $arguments[$argument]) {
                $query[$variable] = $arguments[$argument];
            }
        }

        $target = $this->target($config, $arguments);

        return self::result("{$config->name} (GET {$target})", $this->upstreamClient->request('GET', $target, ['query' => $query]));
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function operation(StoredAffordance $config, array $arguments): CallToolResult
    {
        $contentType = 'PATCH' === $config->method ? 'application/merge-patch+json' : 'application/ld+json';
        $options = [
            'headers' => ['Content-Type' => $contentType],
        ];
        $target = $this->target($config, $arguments);

        if ('DELETE' !== $config->method) {
            $body = null !== $config->payloadParam ? $arguments[$config->payloadParam] ?? [] : $this->bodyProperties($config, $arguments);
            if ([] !== $body) {
                $options['json'] = $body;
            }
        }

        return self::result("{$config->name} ({$config->method} {$target})", $this->upstreamClient->request((string) $config->method, $target, $options));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function bodyProperties(StoredAffordance $config, array $arguments): array
    {
        $body = [];
        foreach (array_keys((array) ($config->inputSchema['properties'] ?? [])) as $name) {
            if ($name !== $config->targetParam && $name !== $config->parentParam && \array_key_exists($name, $arguments)) {
                $body[$name] = $arguments[$name];
            }
        }

        return $body;
    }

    private static function result(string $label, ResponseInterface $response): CallToolResult
    {
        $status = $response->getStatusCode();
        $body = $response->getContent(false);

        if ($status >= 400) {
            return CallToolResult::error([new TextContent("{$label} answered HTTP {$status}:\n{$body}")]);
        }

        return new CallToolResult([new TextContent('' === $body ? "{$label} succeeded (HTTP {$status})." : $body)]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function target(StoredAffordance $config, array $arguments): string
    {
        if (null !== $config->link) {
            return $this->followLink($this->argument($arguments, $config->parentParam ?? ''), $config->link);
        }

        if (null !== $config->targetParam) {
            $uri = $this->argument($arguments, $config->targetParam);
            if ([] === $config->advertisedBy) {
                return $uri;
            }

            foreach ($config->advertisedBy as $resource) {
                if (Iri::path($resource) === Iri::path($uri)) {
                    return $resource;
                }
            }

            throw new \InvalidArgumentException(\sprintf('"%s" is only available on %s. Read "%s" first: run it only if that resource lists it in hydra:operation.', $config->name, implode(', ', $config->advertisedBy), $uri));
        }

        return $config->uri ?? throw new \LogicException(\sprintf('Tool "%s" has no target.', $config->name));
    }

    private function followLink(string $parent, string $link): string
    {
        $representation = json_decode($this->upstreamClient->request('GET', $parent)->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        $target = $representation->{$link} ?? null;
        if ($target instanceof \stdClass) {
            $target = $target->{'@id'} ?? null;
        }

        if (!\is_string($target) || '' === $target) {
            throw new \RuntimeException(\sprintf('"%s" has no "%s" link.', $parent, $link));
        }

        return $target;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function argument(array $arguments, string $name): string
    {
        $value = $arguments[$name] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new \InvalidArgumentException(\sprintf('Argument "%s" is required.', $name));
        }

        return $value;
    }
}
