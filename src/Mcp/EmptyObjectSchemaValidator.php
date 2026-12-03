<?php

declare(strict_types=1);

namespace App\Mcp;

use Mcp\Capability\Discovery\SchemaValidator;

/**
 * Tool arguments reach the validator decoded as PHP arrays, where an empty JSON object and an empty
 * JSON array are both []. The schema tells them apart: [] where it expects an object is an object.
 */
final class EmptyObjectSchemaValidator extends SchemaValidator
{
    public function validateAgainstJsonSchema(mixed $data, array|object $schema): array
    {
        return parent::validateAgainstJsonSchema(
            self::restoreEmptyObjects($data, json_decode(json_encode($schema, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR)),
            $schema,
        );
    }

    private static function restoreEmptyObjects(mixed $data, mixed $schema): mixed
    {
        if (!\is_array($data) || !\is_array($schema)) {
            return $data;
        }

        if ([] === $data) {
            return 'object' === ($schema['type'] ?? null) ? new \stdClass() : $data;
        }

        foreach ($schema['properties'] ?? [] as $name => $propertySchema) {
            if (\array_key_exists($name, $data)) {
                $data[$name] = self::restoreEmptyObjects($data[$name], $propertySchema);
            }
        }

        return $data;
    }
}
