<?php

declare(strict_types=1);

namespace App\Mcp\Format;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * RFC 8288 Link header, enough of it to find a target by relation type.
 */
final class LinkHeader
{
    public static function find(ResponseInterface $response, string $rel): ?string
    {
        foreach ($response->getHeaders(false)['link'] ?? [] as $header) {
            preg_match_all('/<([^>]*)>([^<]*)/', $header, $links, \PREG_SET_ORDER);
            foreach ($links as [, $target, $parameters]) {
                if (preg_match('/(?:^|;)\s*rel\s*=\s*(?:"([^"]*)"|([^\s;,]+))/i', $parameters, $match)
                    && \in_array(strtolower($rel), explode(' ', strtolower(trim($match[1] ?: ($match[2] ?? '')))), true)) {
                    return $target;
                }
            }
        }

        return null;
    }
}
