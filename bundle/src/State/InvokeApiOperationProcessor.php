<?php

declare(strict_types=1);

namespace ApiToMcp\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiToMcp\ApiResource\InvokeApiOperation;
use ApiToMcp\Mcp\QueryParameterStyle;
use ApiToMcp\Mcp\QueryString;
use ApiToMcp\Mcp\ResourceDescriber;
use ApiToMcp\Mcp\UriTemplate;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Discovery\SchemaValidator;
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
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private HttpClientInterface $upstreamClient,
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
                $names = [];
                foreach ($resource->actions as $offered) {
                    if ($offered->available) {
                        $names[] = $offered->name;
                    }
                }

                $available = implode(', ', $names);

                return self::error("{$data->action} is not an action {$data->uri} offers right now. Available actions: " . ('' === $available ? 'none' : $available) . '.');
            }

            if (null === $action->target || null === $action->method) {
                return self::error("{$action->name} is not available on {$data->uri} right now" . (null === $action->reason ? '' : ": {$action->reason}"));
            }

            $label = "{$action->name} on {$data->uri}";
            if (null !== $rejected = $this->rejected($label, $data->payload, $action->inputSchema)) {
                return $rejected;
            }

            $target = $action->target;
            $payload = $data->payload;
            if ([] !== $action->templateVariables) {
                $values = array_intersect_key($payload, array_flip($action->templateVariables));
                $target = UriTemplate::expand($target, $values);
                $payload = array_diff_key($payload, $values);
            }

            return $this->dispatch($action->method, $target, $label, $payload, $action->encodingType, $action->queryParameters, $action->queryStyles);
        }

        $method = strtoupper($data->method);
        $described = $resource->operation($method);
        if (null === $described) {
            $methods = [];
            foreach ($resource->operations as $offered) {
                $methods[] = $offered->method;
            }

            $available = implode(', ', $methods);

            return self::error("{$method} is not an operation of {$data->uri}. Available: " . ('' === $available ? 'none' : $available) . '.');
        }

        if ('GET' === $method) {
            return $this->read($data->uri, $data->payload, $described->inputSchema, $described->queryStyles);
        }

        return $this->send($method, $data->uri, "{$method} {$data->uri}", $data->payload, $described->inputSchema, $described->encodingType, $described->queryParameters, $described->queryStyles);
    }

    /**
     * A GET answers like read_api_resource: the links and actions of what it returns are needed to go on.
     *
     * @param array<string, mixed>               $payload
     * @param array<string, mixed>               $inputSchema
     * @param array<string, QueryParameterStyle> $queryStyles
     */
    private function read(string $uri, array $payload, array $inputSchema, array $queryStyles): CallToolResult
    {
        if (null !== $rejected = $this->rejected("GET {$uri}", $payload, $inputSchema)) {
            return $rejected;
        }

        $target = QueryString::append($uri, QueryString::build($payload, $queryStyles));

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

        $lines = [];
        foreach ($violations as $violation) {
            $lines[] = \sprintf('- %s: %s', '' === $violation['pointer'] ? '/' : $violation['pointer'], $violation['message']);
        }

        return self::error("Payload rejected for {$label}, nothing was sent upstream:\n" . implode("\n", $lines));
    }

    /**
     * @param array<string, mixed>               $payload
     * @param array<string, mixed>               $inputSchema
     * @param list<string>                       $queryParameters members of the payload sent in the query string, the others being the body
     * @param array<string, QueryParameterStyle> $queryStyles
     */
    private function send(string $method, string $target, string $label, array $payload, array $inputSchema, ?string $encodingType = null, array $queryParameters = [], array $queryStyles = []): CallToolResult
    {
        if (null !== $rejected = $this->rejected($label, $payload, $inputSchema)) {
            return $rejected;
        }

        return $this->dispatch($method, $target, $label, $payload, $encodingType, $queryParameters, $queryStyles);
    }

    /**
     * @param array<string, mixed>               $payload         validated already
     * @param list<string>                       $queryParameters
     * @param array<string, QueryParameterStyle> $queryStyles
     */
    private function dispatch(string $method, string $target, string $label, array $payload, ?string $encodingType, array $queryParameters, array $queryStyles): CallToolResult
    {
        $this->logger->info('Invoking API operation', ['uri' => $target, 'method' => $method]);

        try {
            $query = 'GET' === $method ? $payload : array_intersect_key($payload, array_flip($queryParameters));
            $response = $this->upstreamClient->request($method, QueryString::append($target, QueryString::build($query, $queryStyles)), $this->bodyOptions($method, array_diff_key($payload, $query), $encodingType, [] !== $queryParameters));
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
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function bodyOptions(string $method, array $body, ?string $encodingType, bool $takesQueryParameters): array
    {
        // An operation taking query parameters may have no body at all: none is sent when nothing is left for it.
        if (\in_array($method, ['GET', 'DELETE'], true) || ([] === $body && $takesQueryParameters)) {
            return [];
        }

        return ['json' => [] === $body ? new \stdClass() : $body, 'headers' => ['Content-Type' => $encodingType ?? ('PATCH' === $method ? 'application/merge-patch+json' : 'application/ld+json')]];
    }

    private static function error(string $message): CallToolResult
    {
        return CallToolResult::error([new TextContent($message)]);
    }
}
