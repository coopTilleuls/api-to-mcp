<?php

declare(strict_types=1);

namespace App\Mercure;

final readonly class Listener
{
    /**
     * @param list<string> $uris
     */
    public function __construct(public ListenTopic $topic, public array $uris, public int $openedAt)
    {
    }

    /**
     * @return array{uris: list<string>, iat: int}
     */
    public function payload(): array
    {
        return ['uris' => $this->uris, 'iat' => $this->openedAt];
    }
}
