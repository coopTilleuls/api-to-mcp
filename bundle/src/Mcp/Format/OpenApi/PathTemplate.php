<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format\OpenApi;

/**
 * OpenAPI path templates whose parameters each take a whole segment, like /books/{id}.
 */
final class PathTemplate
{
    /**
     * @param iterable<string> $templates
     *
     * @return array{string, array<string, string>}|null the template matching $path, literal segments winning over parameters, and the parameter values
     */
    public static function match(string $path, iterable $templates): ?array
    {
        $segments = self::segments($path);
        $best = null;
        $bestScore = '';

        foreach ($templates as $template) {
            $templateSegments = self::segments($template);
            if (\count($templateSegments) !== \count($segments)) {
                continue;
            }

            $score = '';
            $parameters = [];
            foreach ($templateSegments as $i => $segment) {
                if (null !== $name = self::parameter($segment)) {
                    $parameters[$name] = rawurldecode($segments[$i]);
                    $score .= '0';
                } elseif ($segment === $segments[$i]) {
                    $score .= '1';
                } else {
                    continue 2;
                }
            }

            if (null === $best || strcmp($score, $bestScore) > 0) {
                $best = [$template, $parameters];
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * @param array<string, scalar> $parameters
     *
     * @return string|null null when a parameter of the template has no value
     */
    public static function expand(string $template, array $parameters): ?string
    {
        $segments = [];
        foreach (self::segments($template) as $segment) {
            $name = self::parameter($segment);
            if (null !== $name && !isset($parameters[$name])) {
                return null;
            }

            $segments[] = null === $name ? $segment : rawurlencode((string) $parameters[$name]);
        }

        return '/' . implode('/', $segments);
    }

    /**
     * @return string|null the segment $child adds to $parent when it adds exactly one
     */
    public static function extraSegment(string $parent, string $child): ?string
    {
        $parentSegments = self::segments($parent);
        $childSegments = self::segments($child);

        return \count($childSegments) === \count($parentSegments) + 1 && \array_slice($childSegments, 0, -1) === $parentSegments ? end($childSegments) : null;
    }

    public static function parameter(string $segment): ?string
    {
        return preg_match('/^\{([^{}]+)\}$/', $segment, $match) ? $match[1] : null;
    }

    /**
     * @return list<string>
     */
    private static function segments(string $path): array
    {
        $path = trim($path, '/');

        return '' === $path ? [] : explode('/', $path);
    }
}
