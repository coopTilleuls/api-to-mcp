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
        foreach ($this->actions as $action) {
            if ($action->name === $name) {
                return $action;
            }
        }

        return null;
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
        $operations = [];
        foreach ($this->operations as $key => $operation) {
            $operations[$key] = $operation->toArray($this->uri);
        }

        $described = [
            'resource' => $this->resource,
            ...(null === $this->upstream ? [] : ['upstream' => $this->upstream]),
            'operations' => $operations,
        ];

        foreach ($this->memberOperations as $key => $operation) {
            $described['memberOperations'][$key] = $operation->toArray();
        }

        foreach ($this->actions as $key => $action) {
            $described['actions'][$key] = $action->toArray();
        }

        foreach ($this->links as $key => $link) {
            $described['links'][$key] = $link->toArray();
        }

        return $described;
    }
}
