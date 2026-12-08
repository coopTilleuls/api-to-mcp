<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

/**
 * How a query parameter holding an array or an object is written, in the terms of OpenAPI's style and explode.
 */
final readonly class QueryParameterStyle
{
    public bool $explode;

    public function __construct(public QueryStyle $style = QueryStyle::Form, ?bool $explode = null)
    {
        $this->explode = $explode ?? QueryStyle::Form === $style;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return string|null null when the style does not say how to write this value, empty when there is nothing to write
     */
    public function write(string $name, array $value): ?string
    {
        if ([] === $value) {
            return '';
        }

        if (QueryStyle::DeepObject === $this->style || !array_all($value, static fn (mixed $item): bool => null === $item || \is_scalar($item))) {
            return null;
        }

        $name = rawurlencode($name);
        $isList = array_is_list($value);
        $items = array_map(self::encode(...), $value);

        if ($this->explode && $isList && [] !== $items) {
            return implode('&', array_map(static fn (string $item): string => "{$name}={$item}", $items));
        }

        if ($this->explode && !$isList) {
            if (QueryStyle::Form !== $this->style) {
                return null;
            }

            return implode('&', array_map(static fn (string $key, string $item): string => rawurlencode($key) . '=' . $item, array_map(strval(...), array_keys($items)), $items));
        }

        if (!$isList) {
            $items = array_merge(...array_map(static fn (string $key, string $item): array => [rawurlencode($key), $item], array_map(strval(...), array_keys($items)), $items));
        }

        return $name . '=' . implode(match ($this->style) {
            QueryStyle::SpaceDelimited => '%20',
            QueryStyle::PipeDelimited => '%7C',
            default => ',',
        }, $items);
    }

    private static function encode(mixed $item): string
    {
        return rawurlencode(\is_bool($item) ? ($item ? 'true' : 'false') : (string) $item);
    }
}
