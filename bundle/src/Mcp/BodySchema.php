<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

final class BodySchema
{
    /**
     * Closes a request body schema to undeclared fields so that a payload the documentation does not describe is
     * refused instead of silently ignored upstream. For a JSON-LD body, only the keywords @id, @type and @context stay allowed: a pattern on "@" alone lets a model send "@status".
     * A schema without declared property is left open: the documentation may simply not describe the body.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function close(array $schema, string $method, bool $jsonLd = true): array
    {
        if (!\in_array($method, ['POST', 'PUT', 'PATCH'], true) || [] === (array) ($schema['properties'] ?? [])) {
            return $schema;
        }

        return $schema + ['additionalProperties' => false] + ($jsonLd ? ['patternProperties' => ['^@(id|type|context)$' => new \stdClass()]] : []);
    }
}
