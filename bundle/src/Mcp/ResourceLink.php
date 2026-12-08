<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

final readonly class ResourceLink
{
    public function __construct(
        public string $rel,
        public string $uri,
        public ?string $title = null,
    ) {
    }

    /**
     * @return array{rel: string, uri: string, title?: string}
     */
    public function toArray(): array
    {
        return ['rel' => $this->rel, 'uri' => $this->uri] + (null === $this->title ? [] : ['title' => $this->title]);
    }
}
