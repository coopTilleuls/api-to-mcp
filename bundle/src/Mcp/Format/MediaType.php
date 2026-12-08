<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use Symfony\Contracts\HttpClient\ResponseInterface;

final class MediaType
{
    public static function of(ResponseInterface $response): ?string
    {
        $header = $response->getHeaders(false)['content-type'][0] ?? null;

        return null === $header ? null : strtolower(trim(explode(';', $header, 2)[0]));
    }

    public static function isJson(?string $mediaType): bool
    {
        return 'application/json' === $mediaType || str_ends_with($mediaType ?? '', '+json');
    }
}
