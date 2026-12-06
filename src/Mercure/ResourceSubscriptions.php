<?php

declare(strict_types=1);

namespace App\Mercure;

final class ResourceSubscriptions
{
    private const int MAX_URIS = 100;
    private const int MAX_LENGTH = 512;

    /**
     * The resource URIs of a subscriptions/listen request a delegated stream will carry notifications for. They travel in the hub token, hence the bounds.
     *
     * @return list<string>
     */
    public static function agreed(mixed $params): array
    {
        $requested = \is_array($params) && \is_array($params['notifications'] ?? null) ? ($params['notifications']['resourceSubscriptions'] ?? null) : null;
        if (!\is_array($requested)) {
            return [];
        }

        $agreed = [];
        foreach ($requested as $uri) {
            if (\is_string($uri) && '' !== $uri && \strlen($uri) <= self::MAX_LENGTH && 1 !== preg_match('/[\x00-\x1F\x7F]/', $uri)) {
                $agreed[$uri] = true;
            }
        }

        return \array_slice(array_map(strval(...), array_keys($agreed)), 0, self::MAX_URIS);
    }
}
