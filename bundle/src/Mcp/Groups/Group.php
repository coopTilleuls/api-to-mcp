<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Groups;

final readonly class Group implements \JsonSerializable
{
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public string $classId,
    ) {
    }

    /**
     * @return array{name: string, title: string, description: string}
     */
    public function jsonSerialize(): array
    {
        return ['name' => $this->name, 'title' => $this->title, 'description' => $this->description];
    }
}
