<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

/**
 * Serializable metadata for a discovered affordance, persisted across HTTP requests via get_object_vars()
 * and named argument spread.
 *
 * It never holds a target discovered on one resource for use on another. The target is resolved at call time:
 * the $link value read from the parent IRI (argument $parentParam), the $targetParam argument (one of $advertisedBy
 * when set), else the fixed $uri. Target arguments never take the name of a body property or a template variable.
 */
final class StoredAffordance
{
    /**
     * @param array<string, mixed>  $inputSchema
     * @param array<string, string> $paramNames   search argument name => template variable
     * @param list<string>          $advertisedBy resources whose representation advertised this operation inline
     * @param string|null           $targetParam  argument holding the IRI of the target: the resource of an operation, the collection of a search
     * @param string|null           $payloadParam argument holding the whole body, when the body properties are unknown
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly string $type, // 'search' or 'operation'
        public readonly ?string $uri = null,
        public readonly array $paramNames = [],
        public readonly ?string $method = null,
        public readonly ?string $link = null,
        public readonly ?string $parentParam = null,
        public readonly array $advertisedBy = [],
        public readonly ?string $targetParam = null,
        public readonly ?string $payloadParam = null,
    ) {
    }

    public function withAdvertisedBy(string $resource): self
    {
        if (\in_array($resource, $this->advertisedBy, true)) {
            return $this;
        }

        return new self(...['advertisedBy' => [...$this->advertisedBy, $resource]] + get_object_vars($this));
    }

    public function sameBinding(self $other): bool
    {
        return [$this->type, $this->method, $this->uri, $this->link, $this->parentParam, $this->targetParam, [] === $this->advertisedBy]
            === [$other->type, $other->method, $other->uri, $other->link, $other->parentParam, $other->targetParam, [] === $other->advertisedBy];
    }
}
