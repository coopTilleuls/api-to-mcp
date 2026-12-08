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

        if (QueryStyle::DeepObject === $this->style) {
            return null;
        }

        $items = [];
        foreach ($value as $key => $item) {
            if (null !== $item && !\is_scalar($item)) {
                return null;
            }
            $items[$key] = self::encode($item);
        }

        $name = rawurlencode($name);
        $isList = array_is_list($items);

        if ($this->explode && !$isList && QueryStyle::Form !== $this->style) {
            return null;
        }

        $parts = [];
        foreach ($items as $key => $item) {
            if ($this->explode) {
                $parts[] = ($isList ? $name : rawurlencode((string) $key)) . '=' . $item;
            } elseif ($isList) {
                $parts[] = $item;
            } else {
                $parts[] = rawurlencode((string) $key);
                $parts[] = $item;
            }
        }

        if ($this->explode) {
            return implode('&', $parts);
        }

        return $name . '=' . implode(match ($this->style) {
            QueryStyle::SpaceDelimited => '%20',
            QueryStyle::PipeDelimited => '%7C',
            default => ',',
        }, $parts);
    }

    private static function encode(mixed $item): string
    {
        return rawurlencode(\is_bool($item) ? ($item ? 'true' : 'false') : (string) $item);
    }
}
