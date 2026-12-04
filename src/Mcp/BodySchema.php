<?php

declare(strict_types=1);

namespace App\Mcp;

final class BodySchema
{
    /**
     * Closes a request body schema to undeclared fields so that a payload the documentation does not describe is
     * refused instead of silently ignored upstream. Only the JSON-LD keywords @id, @type and @context stay allowed: a pattern on "@" alone lets a model send "@status".
     * A schema without declared property is left open: the documentation may simply not describe the body.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function close(array $schema, string $method): array
    {
        if (!\in_array($method, ['POST', 'PUT', 'PATCH'], true) || [] === (array) ($schema['properties'] ?? [])) {
            return $schema;
        }

        return $schema + ['additionalProperties' => false, 'patternProperties' => ['^@(id|type|context)$' => new \stdClass()]];
    }
}
