<?php

declare(strict_types=1);

namespace App\Mcp\Format\OpenApi;

use App\Mcp\BodySchema;
use App\Mcp\OperationDescription;

/**
 * Describes one OpenAPI operation: query parameters for GET, the request body otherwise.
 */
final readonly class OperationReader
{
    private const array PREFERRED_MEDIA_TYPES = ['application/json', 'application/merge-patch+json'];
    private const string DEFAULT_ENCODING = 'application/json';

    public function __construct(private OpenApiDocument $document)
    {
    }

    public function describe(string $method, \stdClass $operation, \stdClass $pathItem): OperationDescription
    {
        $method = strtoupper($method);
        $title = \is_string($operation->operationId ?? null) ? $operation->operationId : null;
        $description = $operation->summary ?? $operation->description ?? null;
        $description = \is_string($description) ? $description : '';

        return match ($method) {
            'GET' => new OperationDescription($method, $title, $description, $this->querySchema($operation, $pathItem)),
            'DELETE' => new OperationDescription($method, $title, $description, ['type' => 'object', 'properties' => new \stdClass()]),
            default => new OperationDescription($method, $title, $description, ...$this->bodySchema($operation->requestBody ?? null, $method)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function querySchema(\stdClass $operation, \stdClass $pathItem): array
    {
        $properties = [];
        $required = [];
        $seen = [];

        foreach ([...(array) ($operation->parameters ?? []), ...(array) ($pathItem->parameters ?? [])] as $parameter) {
            $parameter = $this->document->dereference($parameter);
            $name = $parameter->name ?? null;
            $in = $parameter->in ?? null;
            if (!\is_string($name) || !\is_string($in) || isset($seen[$in.' '.$name])) {
                continue;
            }

            $seen[$in.' '.$name] = true;
            if ('query' !== $in) {
                continue;
            }

            $properties[$name] = $this->document->resolve($parameter->schema ?? new \stdClass());
            if (true === ($parameter->required ?? false)) {
                $required[] = $name;
            }
        }

        $schema = ['type' => 'object', 'properties' => [] === $properties ? new \stdClass() : $properties];

        return [] === $required ? $schema : $schema + ['required' => $required];
    }

    /**
     * @return array{array<string, mixed>, string}
     */
    private function bodySchema(mixed $requestBody, string $method): array
    {
        $content = $this->document->resolve($this->document->dereference($requestBody))->content ?? null;
        $mediaTypes = $content instanceof \stdClass ? array_map('strval', array_keys(get_object_vars($content))) : [];
        $mediaType = array_find(self::PREFERRED_MEDIA_TYPES, static fn (string $type): bool => \in_array($type, $mediaTypes, true)) ?? $mediaTypes[0] ?? null;

        $schema = null === $mediaType ? null : $content->{$mediaType}->schema ?? null;
        if (!$schema instanceof \stdClass) {
            return [['type' => 'object', 'properties' => new \stdClass()], $mediaType ?? self::DEFAULT_ENCODING];
        }

        $schema = get_object_vars($schema);
        if (($schema['properties'] ?? null) instanceof \stdClass) {
            $schema['properties'] = self::withoutReadOnly($schema['properties'], $schema);
        }

        return [BodySchema::close($schema, $method, jsonLd: false), $mediaType];
    }

    /**
     * @param array<string, mixed> $schema the schema holding $properties, whose required list loses the dropped names
     */
    private static function withoutReadOnly(\stdClass $properties, array &$schema): \stdClass
    {
        $kept = new \stdClass();
        foreach (get_object_vars($properties) as $name => $property) {
            if (true === ($property->readOnly ?? false)) {
                if (\is_array($schema['required'] ?? null)) {
                    $schema['required'] = array_values(array_diff($schema['required'], [$name]));
                }

                continue;
            }

            $kept->{$name} = $property;
        }

        return $kept;
    }
}
