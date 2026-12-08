<?php

declare(strict_types=1);

namespace ApiToMcp\JsonLd;

/**
 * The top-level nodes of an expanded JSON-LD document.
 */
final class JsonLdDocument
{
    /**
     * @param JsonLdNode[] $nodes
     */
    public function __construct(private readonly array $nodes)
    {
    }

    public function first(): ?JsonLdNode
    {
        return $this->nodes[0] ?? null;
    }

    /**
     * @return JsonLdNode[]
     */
    public function all(): array
    {
        return $this->nodes;
    }

    public function isEmpty(): bool
    {
        return [] === $this->nodes;
    }

    /**
     * @param array<\stdClass> $expanded
     */
    public static function fromExpanded(array $expanded): self
    {
        $nodes = [];
        foreach ($expanded as $node) {
            $nodes[] = new JsonLdNode($node);
        }

        return new self($nodes);
    }
}
