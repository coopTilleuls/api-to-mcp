<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use GuzzleHttp\UriTemplate\UriTemplate as Rfc6570;

/**
 * RFC 6570 URI templates.
 */
final class UriTemplate
{
    /**
     * @return list<string>
     */
    public static function variables(string $template): array
    {
        preg_match_all('/\{[+#.\/;?&=,!@|]?([^}]*)\}/', $template, $expressions);
        $names = [];
        foreach ($expressions[1] as $expression) {
            foreach (explode(',', $expression) as $spec) {
                $name = (string) preg_replace('/(?::\d+|\*)$/', '', trim($spec));
                if ('' !== $name) {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * @param array<string, mixed> $values
     */
    public static function expand(string $template, array $values): string
    {
        return Rfc6570::expand($template, $values);
    }
}
