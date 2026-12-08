<?php

declare(strict_types=1);

namespace ApiToMcp\JsonLd;

final class JsonLdNode
{
    public function __construct(private readonly \stdClass $data)
    {
    }

    public function value(string $iri): mixed
    {
        $values = $this->resolveProperty($iri);
        if ([] === $values) {
            return null;
        }

        $first = $values[0] ?? null;

        return $first instanceof \stdClass ? ($first->{'@value'} ?? null) : $first;
    }

    public function id(string $iri): ?string
    {
        $values = $this->resolveProperty($iri);
        if ([] === $values) {
            return null;
        }

        $first = $values[0] ?? null;

        return $first instanceof \stdClass ? ($first->{'@id'} ?? null) : null;
    }

    public function nodeId(): ?string
    {
        return $this->data->{'@id'} ?? null;
    }

    /**
     * @return string[]
     */
    public function types(): array
    {
        return $this->data->{'@type'} ?? [];
    }

    /**
     * @return JsonLdNode[]
     */
    public function all(string $iri): array
    {
        $nodes = [];
        foreach ($this->resolveProperty($iri) as $item) {
            $nodes[] = new self($item);
        }

        return $nodes;
    }

    public function first(string $iri): ?self
    {
        $values = $this->resolveProperty($iri);

        return isset($values[0]) ? new self($values[0]) : null;
    }

    public function raw(): \stdClass
    {
        return $this->data;
    }

    /**
     * Resolve a property from an expanded node, with fallback to local name matching.
     *
     * When a document's @context uses @vocab, compact terms expand to the @vocab
     * namespace instead of the expected Hydra IRI. This method first tries an exact
     * match, then falls back to matching by local name.
     *
     * @return array<mixed>
     */
    private function resolveProperty(string $iri): array
    {
        if (isset($this->data->{$iri})) {
            return $this->data->{$iri};
        }

        $localName = self::localName($iri);
        if (null === $localName) {
            return [];
        }

        foreach (get_object_vars($this->data) as $key => $values) {
            if ('@' === ($key[0] ?? '')) {
                continue;
            }
            if (self::localName($key) === $localName) {
                return $values;
            }
        }

        return [];
    }

    private static function localName(string $iri): ?string
    {
        if (str_contains($iri, '#')) {
            return substr($iri, strrpos($iri, '#') + 1);
        }

        $path = parse_url($iri, \PHP_URL_PATH);
        if (null !== $path && '' !== $path) {
            return basename($path);
        }

        return null;
    }
}
