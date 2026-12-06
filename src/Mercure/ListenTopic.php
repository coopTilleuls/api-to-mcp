<?php

declare(strict_types=1);

namespace App\Mercure;

final readonly class ListenTopic
{
    private const string PREFIX = 'urn:mcp:listen:';

    private function __construct(public int|string $id, private string $nonce)
    {
    }

    public static function forSubscription(int|string $id): self
    {
        return new self($id, bin2hex(random_bytes(16)));
    }

    public static function fromString(string $topic): ?self
    {
        if (1 !== preg_match('/^urn:mcp:listen:([A-Za-z0-9_-]+):([0-9a-f]{32})$/', $topic, $matches)) {
            return null;
        }

        $json = base64_decode(strtr($matches[1], '-_', '+/'), true);
        if (false === $json) {
            return null;
        }

        try {
            $id = json_decode($json, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return \is_int($id) || \is_string($id) ? new self($id, $matches[2]) : null;
    }

    public function toString(): string
    {
        return self::PREFIX.rtrim(strtr(base64_encode(json_encode($this->id, \JSON_THROW_ON_ERROR)), '+/', '-_'), '=').':'.$this->nonce;
    }
}
