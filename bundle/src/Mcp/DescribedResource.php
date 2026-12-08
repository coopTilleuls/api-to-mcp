<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

final readonly class DescribedResource
{
    /**
     * @param list<OperationDescription>            $operations       operations on $uri itself, one per method
     * @param list<OperationDescription>            $memberOperations operations on each member URI of a collection
     * @param list<ResourceAction>                  $actions          named actions the resource offers right now, each with its own target
     * @param list<ResourceLink>                    $links            related resources the representation or the Link header of its response points to
     * @param \stdClass|array<mixed>|string|null    $resource         the body as text when it is not JSON, null when the read was refused
     * @param array{status: int, body: string}|null $upstream         what the API answered when it refused the read
     */
    public function __construct(
        public string $uri,
        public \stdClass|array|string|null $resource,
        public array $operations,
        public array $memberOperations = [],
        public array $actions = [],
        public array $links = [],
        public ?array $upstream = null,
    ) {
    }

    /**
     * @param list<ResourceLink> $links
     */
    public function withLinks(array $links): self
    {
        return new self($this->uri, $this->resource, $this->operations, $this->memberOperations, $this->actions, $links, $this->upstream);
    }

    public function action(string $name): ?ResourceAction
    {
        return array_find($this->actions, static fn (ResourceAction $action): bool => $action->name === $name);
    }

    public function operation(string $method): ?OperationDescription
    {
        foreach ($this->operations as $operation) {
            if ($operation->method === $method) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $described = [
            'resource' => $this->resource,
            ...(null === $this->upstream ? [] : ['upstream' => $this->upstream]),
            'operations' => array_map(fn (OperationDescription $operation): array => $operation->toArray($this->uri), $this->operations),
        ];

        if ([] !== $this->memberOperations) {
            $described['memberOperations'] = array_map(static fn (OperationDescription $operation): array => $operation->toArray(), $this->memberOperations);
        }

        if ([] !== $this->actions) {
            $described['actions'] = array_map(static fn (ResourceAction $action): array => $action->toArray(), $this->actions);
        }

        if ([] !== $this->links) {
            $described['links'] = array_map(static fn (ResourceLink $link): array => $link->toArray(), $this->links);
        }

        return $described;
    }
}
