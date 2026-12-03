<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * Something the server says can be done from a resource right now, whatever format advertised it.
 */
final readonly class ResourceAction
{
    /**
     * @param array<string, mixed> $inputSchema JSON Schema of the request body
     */
    public function __construct(
        public string $name,
        public string $target,
        public string $method,
        public string $description,
        public array $inputSchema,
        public ?string $encodingType = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'action' => $this->name,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
        ];
    }
}
