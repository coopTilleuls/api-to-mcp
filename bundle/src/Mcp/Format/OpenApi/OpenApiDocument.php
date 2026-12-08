<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format\OpenApi;

final readonly class OpenApiDocument
{
    public const array METHODS = ['get', 'put', 'post', 'patch', 'delete'];

    public function __construct(private \stdClass $document)
    {
    }

    public function info(string $field): ?string
    {
        $value = $this->document->info->{$field} ?? null;

        return \is_string($value) ? $value : null;
    }

    /**
     * The path of the first server URL, which prefixes every path of the document.
     */
    public function basePath(): string
    {
        $url = $this->document->servers[0]->url ?? null;
        if (!\is_string($url) || str_contains($url, '{')) {
            return '';
        }

        return rtrim((string) parse_url($url, \PHP_URL_PATH), '/');
    }

    /**
     * @return array<string, \stdClass>
     */
    public function paths(): array
    {
        $paths = [];
        foreach (get_object_vars($this->document->paths ?? new \stdClass()) as $template => $item) {
            $item = $this->dereference($item);
            if ($item instanceof \stdClass) {
                $paths[(string) $template] = $item;
            }
        }

        return $paths;
    }

    /**
     * @return array{string, string, \stdClass}|null path template, method and operation
     */
    public function operationById(string $operationId): ?array
    {
        foreach ($this->paths() as $template => $item) {
            foreach (self::METHODS as $method) {
                if (($item->{$method}->operationId ?? null) === $operationId) {
                    return [$template, $method, $item->{$method}];
                }
            }
        }

        return null;
    }

    /**
     * @return array{string, string, \stdClass}|null
     */
    public function operationByRef(string $operationRef): ?array
    {
        $tokens = self::tokens($operationRef);
        if (3 !== \count($tokens) || 'paths' !== $tokens[0] || !\in_array($tokens[2], self::METHODS, true)) {
            return null;
        }

        $operation = $this->paths()[$tokens[1]]->{$tokens[2]} ?? null;

        return $operation instanceof \stdClass ? [$tokens[1], $tokens[2], $operation] : null;
    }

    /**
     * Follows a $ref on $node itself, without resolving what it contains.
     */
    public function dereference(mixed $node): mixed
    {
        $seen = [];
        while ($node instanceof \stdClass && \is_string($ref = $node->{'$ref'} ?? null) && str_starts_with($ref, '#/') && !isset($seen[$ref])) {
            $seen[$ref] = true;
            $node = self::pointer($this->document, $ref) ?? $node;
        }

        return $node;
    }

    /**
     * Inlines every #/components/ reference; a reference met again inside itself becomes an empty schema.
     *
     * @param array<string, true> $stack
     */
    public function resolve(mixed $node, array $stack = []): mixed
    {
        if (\is_array($node)) {
            $items = [];
            foreach ($node as $key => $item) {
                $items[$key] = $this->resolve($item, $stack);
            }

            return $items;
        }

        if (!$node instanceof \stdClass) {
            return $node;
        }

        $ref = $node->{'$ref'} ?? null;
        if (\is_string($ref) && str_starts_with($ref, '#/components/')) {
            if (isset($stack[$ref])) {
                return new \stdClass();
            }

            $target = self::pointer($this->document, $ref);

            return null === $target ? $node : $this->resolve($target, $stack + [$ref => true]);
        }

        $copy = new \stdClass();
        foreach (get_object_vars($node) as $key => $value) {
            $copy->{$key} = $this->resolve($value, $stack);
        }

        return $copy;
    }

    /**
     * RFC 6901 JSON pointer in a URI fragment, like #/components/schemas/Book.
     */
    public static function pointer(mixed $node, string $pointer): mixed
    {
        foreach (self::tokens($pointer) as $token) {
            $node = match (true) {
                $node instanceof \stdClass => property_exists($node, $token) ? $node->{$token} : null,
                \is_array($node) => $node[$token] ?? null,
                default => null,
            };
            if (null === $node) {
                return null;
            }
        }

        return $node;
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $pointer): array
    {
        $pointer = ltrim($pointer, '#');
        if ('' === $pointer) {
            return [];
        }

        $tokens = [];
        foreach (explode('/', substr($pointer, 1)) as $token) {
            $tokens[] = strtr(rawurldecode($token), ['~1' => '/', '~0' => '~']);
        }

        return $tokens;
    }
}
