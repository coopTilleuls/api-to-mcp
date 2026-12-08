<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

final class QueryString
{
    /**
     * @param array<string, mixed>               $parameters
     * @param array<string, QueryParameterStyle> $styles     an array without a style, or that its style does not cover, is written the PHP way: name[0]=a&name[1]=b
     */
    public static function build(array $parameters, array $styles = []): string
    {
        $parts = [];
        foreach ($parameters as $name => $value) {
            $style = $styles[$name] ?? null;
            $part = \is_array($value) && null !== $style ? $style->write((string) $name, $value) : null;
            $part ??= http_build_query([$name => self::booleansAsJson($value)], encoding_type: \PHP_QUERY_RFC3986);
            if ('' !== $part) {
                $parts[] = $part;
            }
        }

        return implode('&', $parts);
    }

    /**
     * http_build_query writes true and false as 1 and 0, which an API reading JSON Schema booleans rejects.
     */
    private static function booleansAsJson(mixed $value): mixed
    {
        if (\is_array($value)) {
            $converted = [];
            foreach ($value as $key => $item) {
                $converted[$key] = self::booleansAsJson($item);
            }

            return $converted;
        }

        return \is_bool($value) ? ($value ? 'true' : 'false') : $value;
    }

    public static function append(string $uri, string $query): string
    {
        if ('' === $query) {
            return $uri;
        }

        $fragmentAt = strpos($uri, '#');
        $base = false === $fragmentAt ? $uri : substr($uri, 0, $fragmentAt);
        $fragment = false === $fragmentAt ? '' : substr($uri, $fragmentAt);

        return $base . (str_contains($base, '?') ? '&' : '?') . $query . $fragment;
    }
}
