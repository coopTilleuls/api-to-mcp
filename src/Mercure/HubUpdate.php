<?php

declare(strict_types=1);

namespace App\Mercure;

final readonly class HubUpdate
{
    public function __construct(public string $topic, public string $data, public ?string $type = null)
    {
    }

    /**
     * @return array<string, string>
     */
    public function fields(): array
    {
        $fields = ['topic' => $this->topic, 'data' => $this->data, 'private' => 'on'];

        return null === $this->type ? $fields : $fields + ['type' => $this->type];
    }
}
