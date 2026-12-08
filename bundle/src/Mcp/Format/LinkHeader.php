<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The Link header fields of a response (RFC 8288 section 3).
 */
final class LinkHeader
{
    private const string PARAMETER = ';\s*([^\s=;,"<>]+)(?:\s*=\s*(?:"((?:[^"\\\]|\\\.)*)"|([^\s;,"]*)))?';

    /**
     * @return list<WebLink> targets resolved against the request URI; a link whose anchor is another resource is left out
     */
    public static function parse(ResponseInterface $response): array
    {
        $base = (string) $response->getInfo('url');
        $links = [];

        foreach ($response->getHeaders(false)['link'] ?? [] as $header) {
            preg_match_all('/<([^>]*)>((?:\s*' . self::PARAMETER . ')*)/', $header, $values, \PREG_SET_ORDER);
            foreach ($values as [, $target, $parameters]) {
                $attributes = [];
                preg_match_all('/' . self::PARAMETER . '/', $parameters, $pairs, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
                foreach ($pairs as $pair) {
                    $attributes[strtolower($pair[1])] ??= null !== $pair[2] ? preg_replace('/\\\(.)/', '$1', $pair[2]) : (string) $pair[3];
                }

                if (isset($attributes['anchor']) && self::resolve($attributes['anchor'], $base) !== self::resolve('', $base)) {
                    continue;
                }

                $relations = preg_split('/\s+/', strtolower($attributes['rel'] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
                unset($attributes['rel'], $attributes['anchor']);
                $links[] = new WebLink(self::resolve($target, $base), $relations, $attributes);
            }
        }

        return $links;
    }

    public static function find(ResponseInterface $response, string $rel): ?string
    {
        $rel = strtolower($rel);
        foreach (self::parse($response) as $link) {
            foreach ($link->relations as $relation) {
                if ($relation === $rel) {
                    return $link->target;
                }
            }
        }

        return null;
    }

    /**
     * A reference that is already a URI or an absolute path is kept as written, as the bodies write theirs.
     */
    public static function resolve(string $reference, string $base): string
    {
        return 1 === preg_match('#^(?:[a-z][a-z0-9+.-]*:|/(?!/))#i', $reference) ? $reference : self::absolute($reference, $base);
    }

    /**
     * RFC 3986 section 5.2.
     */
    public static function absolute(string $reference, string $base): string
    {
        if (1 === preg_match('#^[a-z][a-z0-9+.-]*:#i', $reference)) {
            return $reference;
        }

        $parts = parse_url($base) ?: [];
        $scheme = $parts['scheme'] ?? 'https';
        if (str_starts_with($reference, '//')) {
            return "{$scheme}:{$reference}";
        }

        $origin = $scheme . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $origin . match ($reference[0] ?? '') {
            '' => $path . $query,
            '#' => $path . $query . $reference,
            '?' => $path . $reference,
            '/' => $reference,
            default => self::withoutDotSegments(substr($path, 0, (int) strrpos($path, '/') + 1) . $reference),
        };
    }

    private static function withoutDotSegments(string $reference): string
    {
        [$path, $rest] = [strtok($reference, '?#') ?: '/', substr($reference, strcspn($reference, '?#'))];
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                if (\count($kept) > 1) {
                    array_pop($kept);
                }
            } elseif ('.' !== $segment) {
                $kept[] = $segment;
            }
        }

        return implode('/', $kept) . $rest;
    }
}
