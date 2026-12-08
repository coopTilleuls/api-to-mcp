<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocument;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\OpenApi\OperationReader;
use ApiToMcp\Mcp\Format\OpenApi\PathTemplate;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Plain JSON described by an OpenAPI 3 document: the operations of the matched path, its write sub-paths as
 * actions whatever the resource state, and links built from sub-paths, collection members and OpenAPI links.
 * A path of the document is described even when the API refuses to read it.
 */
#[AsTaggedItem(priority: 10)]
final readonly class OpenApiFormat implements ResourceFormat
{
    private const array COLLECTION_PROPERTIES = ['items', 'data', 'results', 'member'];

    public function __construct(private OpenApiDocuments $documents)
    {
    }

    /**
     * Any JSON is read; application/json is the type an API that names no other one answers with.
     */
    public static function mediaTypes(): array
    {
        return ['application/json' => false];
    }

    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool
    {
        if (null !== $body) {
            return MediaType::isJson(MediaType::of($response)) && null !== $this->documents->forResponse($response);
        }

        if (null !== $this->entryPointDocument($response)) {
            return true;
        }

        $status = $response->getStatusCode();
        if ($status >= 500 || ($status < 400 && !MediaType::isJson(MediaType::of($response)))) {
            return false;
        }

        $document = $this->documents->forResponse($response);
        $paths = $document?->paths() ?? [];
        $match = null === $document ? null : PathTemplate::match(self::locate((string) $response->getInfo('url'), $document)[0], array_keys($paths));
        if (null === $match) {
            return false;
        }

        // A path that can be read and answers "not found" is a missing resource, not a refused read.
        return !(\in_array($status, [404, 410], true) && isset($paths[$match[0]]->get));
    }

    /**
     * @param string|null $requestMediaType the request body type to describe the writes with when an operation declares it
     */
    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body, ?string $requestMediaType = null): DescribedResource
    {
        if (null === $body && null !== $document = $this->entryPointDocument($response)) {
            return self::entryPoint($uri, $document);
        }

        $document = $this->documents->forResponse($response);
        [$path, $prefix] = null === $document ? ['', ''] : self::locate($uri, $document);
        $paths = $document?->paths() ?? [];
        $match = PathTemplate::match($path, array_keys($paths));
        if (null === $document || null === $match) {
            return new DescribedResource($uri, $body ?? throw new \LogicException('Not a path of the OpenAPI document.'), []);
        }

        [$template, $parameters] = $match;
        $reader = new OperationReader($document, $requestMediaType);
        $operations = [];
        foreach (self::operations($paths[$template]) as $method => $operation) {
            $operations[] = $reader->describe($method, $operation, $paths[$template]);
        }

        $actions = [];
        $childLinks = [];
        $itemLinks = [];
        $members = null === $body ? null : self::members($body);
        foreach ($paths as $other => $item) {
            $segment = PathTemplate::extraSegment($template, $other);
            if (null === $segment) {
                continue;
            }

            $parameter = PathTemplate::parameter($segment);
            if (null !== $parameter) {
                if (null !== $members && isset($item->get)) {
                    $itemLinks = [...$itemLinks, ...self::itemLinks($members, $other, $parameter, $parameters, $prefix)];
                }

                continue;
            }

            $target = $prefix . PathTemplate::expand($other, $parameters);
            foreach (self::operations($item) as $method => $operation) {
                if ('get' === $method) {
                    $childLinks[] = new ResourceLink($segment, $target);
                    continue;
                }

                $operationId = \is_string($operation->operationId ?? null) ? $operation->operationId : null;
                $actions[] = self::action($reader->describe($method, $operation, $item), null === $operationId ? $method . '_' . SnakeCase::of($segment) : SnakeCase::of($operationId), $target);
            }
        }

        if ([] === $itemLinks && null !== $members) {
            $itemLinks = self::itemLinksBySchema($document, $paths, $template, $members, $prefix);
        }

        [$declaredLinks, $declaredActions] = null === $body ? [[], []] : self::declaredLinks($document, $reader, $paths[$template]->get ?? null, $body, $parameters, $prefix);
        $declared = [];
        foreach ($declaredActions as $declaredAction) {
            $declared[$declaredAction->method][$declaredAction->target] = true;
        }

        $undeclaredActions = [];
        foreach ($actions as $action) {
            if (!isset($declared[$action->method][$action->target])) {
                $undeclaredActions[] = $action;
            }
        }

        // The document knows the path: a refused read, or a body that is not the JSON its Content-Type claims, still has operations.
        $refused = null === $body && $response->getStatusCode() >= 400;

        return new DescribedResource(
            uri: $uri,
            resource: $body ?? ($refused ? null : $response->getContent(false)),
            operations: $operations,
            actions: [...$undeclaredActions, ...$declaredActions],
            links: [...$childLinks, ...$itemLinks, ...$declaredLinks],
            upstream: $refused ? ['status' => $response->getStatusCode(), 'body' => $response->getContent(false)] : null,
        );
    }

    /**
     * The upstream root answers nothing usable, but api_to_mcp.upstream.openapi_document_url describes the API.
     */
    private function entryPointDocument(ResponseInterface $response): ?OpenApiDocument
    {
        $status = $response->getStatusCode();
        if (!\in_array($status, [404, 405], true) && $status >= 300) {
            return null;
        }

        $document = $this->documents->configured();
        if (null === $document) {
            return null;
        }

        $path = rtrim((string) parse_url((string) $response->getInfo('url'), \PHP_URL_PATH), '/');

        return \in_array($path, ['', $document->basePath()], true) ? $document : null;
    }

    private static function entryPoint(string $uri, OpenApiDocument $document): DescribedResource
    {
        $prefix = self::origin($uri) . $document->basePath();
        $links = [];
        foreach (array_keys($document->paths()) as $template) {
            if (!str_contains($template, '{') && '/' !== $template) {
                $links[] = new ResourceLink(ltrim($template, '/'), $prefix . $template);
            }
        }

        $resource = [];
        foreach (['title', 'description'] as $field) {
            if (null !== $value = $document->info($field)) {
                $resource[$field] = $value;
            }
        }

        return new DescribedResource($uri, (object) $resource, [], links: $links);
    }

    /**
     * @return array{string, string} the path relative to the document's base path, and the prefix that turns a document path back into a URI
     */
    private static function locate(string $uri, OpenApiDocument $document): array
    {
        $path = (string) (parse_url($uri, \PHP_URL_PATH) ?? '/');
        $basePath = $document->basePath();
        if ('' !== $basePath && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, \strlen($basePath)) ?: '/';
        }

        return [$path, self::origin($uri) . $basePath];
    }

    private static function origin(string $uri): string
    {
        $parts = parse_url($uri);
        if (!isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * @return array<string, \stdClass>
     */
    private static function operations(\stdClass $pathItem): array
    {
        $operations = [];
        foreach (OpenApiDocument::METHODS as $method) {
            if (($pathItem->{$method} ?? null) instanceof \stdClass) {
                $operations[$method] = $pathItem->{$method};
            }
        }

        return $operations;
    }

    private static function action(OperationDescription $operation, string $name, string $target, ?string $description = null): ResourceAction
    {
        return new ResourceAction(
            name: $name,
            target: $target,
            method: $operation->method,
            description: $description ?? ('' === $operation->description ? $name : $operation->description),
            inputSchema: $operation->inputSchema,
            encodingType: $operation->encodingType,
            queryParameters: $operation->queryParameters,
            queryStyles: $operation->queryStyles,
        );
    }

    /**
     * @param \stdClass|array<mixed> $body
     *
     * @return list<\stdClass>|null the members of a collection-like body
     */
    private static function members(\stdClass|array $body): ?array
    {
        if (\is_array($body)) {
            $members = [];
            foreach ($body as $member) {
                if ($member instanceof \stdClass) {
                    $members[] = $member;
                }
            }

            return $members;
        }

        foreach (self::COLLECTION_PROPERTIES as $property) {
            if (self::isObjectList($body->{$property} ?? null)) {
                return $body->{$property};
            }
        }

        $lists = [];
        foreach (get_object_vars($body) as $value) {
            if (self::isObjectList($value)) {
                $lists[] = $value;
            }
        }

        return 1 === \count($lists) ? $lists[0] : null;
    }

    private static function isObjectList(mixed $value): bool
    {
        if (!\is_array($value) || [] === $value) {
            return false;
        }

        foreach ($value as $member) {
            if (!$member instanceof \stdClass) {
                return false;
            }
        }

        return true;
    }

    /**
     * A list that is not the parent path of its members (a search, a filter): the members are read at the one-parameter
     * path whose GET answers the schema the list is made of.
     *
     * @param array<string, \stdClass> $paths
     * @param list<\stdClass>          $members
     *
     * @return list<ResourceLink>
     */
    private static function itemLinksBySchema(OpenApiDocument $document, array $paths, string $template, array $members, string $prefix): array
    {
        $listed = self::answeredSchema($document, $paths[$template]);
        $memberSchema = 'array' === ($listed->type ?? null) ? ($listed->items->{'$ref'} ?? null) : null;
        if (!\is_string($memberSchema)) {
            return [];
        }

        foreach ($paths as $other => $item) {
            if (1 === preg_match_all('/\{([^}]+)\}/', $other, $found) && $memberSchema === (self::answeredSchema($document, $item)->{'$ref'} ?? null)) {
                return self::itemLinks($members, $other, $found[1][0], [], $prefix);
            }
        }

        return [];
    }

    private static function answeredSchema(OpenApiDocument $document, \stdClass $pathItem): ?\stdClass
    {
        $response = $document->dereference($pathItem->get->responses->{'200'} ?? null);
        $schema = $response instanceof \stdClass ? ($response->content->{'application/json'}->schema ?? null) : null;

        return $schema instanceof \stdClass ? $schema : null;
    }

    /**
     * @param list<\stdClass>       $members
     * @param array<string, string> $parameters
     *
     * @return list<ResourceLink>
     */
    private static function itemLinks(array $members, string $template, string $parameter, array $parameters, string $prefix): array
    {
        $links = [];
        foreach ($members as $member) {
            $value = $member->{$parameter} ?? null;
            if (!\is_string($value) && !\is_int($value) && ('id' === $parameter || str_ends_with($parameter, 'Id') || str_ends_with($parameter, '_id'))) {
                $value = $member->id ?? null;
            }

            if (!\is_string($value) && !\is_int($value)) {
                continue;
            }

            $title = $member->title ?? $member->name ?? null;
            $links[] = new ResourceLink('item', $prefix . PathTemplate::expand($template, [$parameter => $value] + $parameters), \is_string($title) ? $title : null);
        }

        return $links;
    }

    /**
     * OpenAPI links of the GET operation's successful responses, whose parameters are runtime expressions.
     *
     * @param \stdClass|array<mixed> $body
     * @param array<string, string>  $parameters
     *
     * @return array{list<ResourceLink>, list<ResourceAction>}
     */
    private static function declaredLinks(OpenApiDocument $document, OperationReader $reader, mixed $get, \stdClass|array $body, array $parameters, string $prefix): array
    {
        $responses = get_object_vars($document->dereference($get->responses ?? null) ?? new \stdClass());
        $links = [];
        $actions = [];

        foreach ($responses as $status => $response) {
            if (!str_starts_with((string) $status, '2') && 'default' !== $status) {
                continue;
            }

            foreach (get_object_vars($document->dereference($response)->links ?? new \stdClass()) as $name => $link) {
                $link = $document->dereference($link);
                $target = match (true) {
                    \is_string($link->operationId ?? null) => $document->operationById($link->operationId),
                    \is_string($link->operationRef ?? null) => $document->operationByRef($link->operationRef),
                    default => null,
                };
                $values = null === $target ? null : self::evaluate($link->parameters ?? null, $body, $parameters);
                $path = null === $values ? null : PathTemplate::expand($target[0], $values);
                if (null === $path) {
                    continue;
                }

                [, $method, $operation] = $target;
                if ('get' === $method) {
                    $links[] = new ResourceLink((string) $name, $prefix . $path);
                    continue;
                }

                $description = \is_string($link->description ?? null) ? $link->description : null;
                $actions[] = self::action($reader->describe($method, $operation, $document->paths()[$target[0]]), SnakeCase::of((string) $name), $prefix . $path, $description);
            }
        }

        return [$links, $actions];
    }

    /**
     * @param \stdClass|array<mixed> $body
     * @param array<string, string>  $parameters
     *
     * @return array<string, scalar>|null null when one expression is not $response.body#/… or $request.path.…, or yields nothing
     */
    private static function evaluate(mixed $expressions, \stdClass|array $body, array $parameters): ?array
    {
        $values = [];
        foreach ($expressions instanceof \stdClass ? get_object_vars($expressions) : [] as $name => $expression) {
            $name = (string) $name;
            if (preg_match('/^(query|header|cookie)\./', $name)) {
                continue;
            }

            $value = match (true) {
                !\is_string($expression) => null,
                str_starts_with($expression, '$response.body#') => OpenApiDocument::pointer($body, substr($expression, \strlen('$response.body'))),
                str_starts_with($expression, '$request.path.') => $parameters[substr($expression, \strlen('$request.path.'))] ?? null,
                default => null,
            };

            if (!\is_scalar($value)) {
                return null;
            }

            $values[preg_replace('/^path\./', '', $name)] = $value;
        }

        return $values;
    }
}
