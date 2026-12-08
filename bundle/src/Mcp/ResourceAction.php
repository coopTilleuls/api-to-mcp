<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

/**
 * Something the server says can be done from a resource right now, whatever format advertised it,
 * or an action it advertises without a target, which exists but cannot be invoked on this resource.
 */
final readonly class ResourceAction
{
    /**
     * @param array<string, mixed>               $inputSchema       JSON Schema of the payload
     * @param list<string>                       $queryParameters   members of the payload that go to the query string
     * @param array<string, QueryParameterStyle> $queryStyles       how the format writes a query parameter holding an array or an object, by name
     * @param list<string>                       $templateVariables members of the payload that expand $target, an RFC 6570 template
     */
    public function __construct(
        public string $name,
        public ?string $target,
        public ?string $method,
        public string $description,
        public array $inputSchema,
        public ?string $encodingType = null,
        public bool $available = true,
        public ?string $reason = null,
        public array $queryParameters = [],
        public array $queryStyles = [],
        public array $templateVariables = [],
    ) {
    }

    public static function unavailable(string $name, ?string $reason = null): self
    {
        return new self($name, null, null, '', [], available: false, reason: $reason);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (!$this->available) {
            return ['action' => $this->name, 'available' => false] + (null === $this->reason ? [] : ['reason' => $this->reason]);
        }

        return [
            'action' => $this->name,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
        ];
    }
}
