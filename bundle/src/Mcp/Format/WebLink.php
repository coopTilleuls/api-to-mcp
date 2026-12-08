<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

/**
 * One link-value of a Link header (RFC 8288 section 3), whose context is the resource that was requested.
 */
final readonly class WebLink
{
    /**
     * @param list<string>          $relations  lowercased relation types of the first rel parameter
     * @param array<string, string> $attributes target attributes by lowercased name, the first occurrence of each
     */
    public function __construct(
        public string $target,
        public array $relations,
        public array $attributes = [],
    ) {
    }

    public function attribute(string $name): ?string
    {
        return $this->attributes[$name] ?? null;
    }

    /**
     * title* (RFC 8187) wins over title when its charset is UTF-8, the only one a recipient has to support.
     */
    public function title(): ?string
    {
        if (1 === preg_match("/^UTF-8'[^']*'(.*)$/i", $this->attributes['title*'] ?? '', $encoded)) {
            return rawurldecode($encoded[1]);
        }

        return $this->attributes['title'] ?? null;
    }
}
