<?php

declare(strict_types=1);

namespace App\Mcp;

final readonly class OperationDescription
{
    /**
     * @param array<string, mixed> $inputSchema  JSON Schema of the payload (request body, or query parameters for GET)
     * @param string|null          $encodingType content type of the request body, the invoker's default when null
     * @param list<string>         $queryParameters members of the payload of a non-GET operation that go to the query string
     */
    public function __construct(
        public string $method,
        public ?string $title,
        public string $description,
        public array $inputSchema,
        public ?string $encodingType = null,
        public array $queryParameters = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(?string $uri = null): array
    {
        return array_filter([
            'method' => $this->method,
            'uri' => $uri,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $this->inputSchema,
        ], static fn (mixed $value): bool => null !== $value);
    }
}
