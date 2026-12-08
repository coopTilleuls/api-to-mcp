<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

final class SnakeCase
{
    public static function of(string $label): string
    {
        $words = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $label) ?? $label;

        return trim(strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $words) ?? $words), '_');
    }
}
