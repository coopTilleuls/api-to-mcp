<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format\OpenApi;

use ApiToMcp\Mcp\BodySchema;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\QueryParameterStyle;
use ApiToMcp\Mcp\QueryStyle;

/**
 * Describes one OpenAPI operation. Its payload is one object: query parameters, plus the members of a JSON object
 * request body, which win over a query parameter of the same name. Path parameters are already in the URI.
 */
final readonly class OperationReader
{
    private const array PREFERRED_MEDIA_TYPES = ['application/json', 'application/merge-patch+json'];
    private const string DEFAULT_ENCODING = 'application/json';

    /**
     * @param string|null $preferredMediaType the request body type used whenever an operation declares it, whatever else it declares
     */
    public function __construct(private OpenApiDocument $document, private ?string $preferredMediaType = null)
    {
    }

    public function describe(string $method, \stdClass $operation, \stdClass $pathItem): OperationDescription
    {
        $method = strtoupper($method);
        $title = \is_string($operation->operationId ?? null) ? $operation->operationId : null;
        $description = $operation->summary ?? $operation->description ?? null;
        $description = \is_string($description) ? $description : '';
        [$query, $required, $styles] = $this->queryParameters($operation, $pathItem);

        $body = \in_array($method, ['GET', 'DELETE'], true) ? null : $this->bodySchema($operation->requestBody ?? null, $method);
        if (null === $body) {
            $schema = ['type' => 'object', 'properties' => [] === $query ? new \stdClass() : $query] + ([] === $required ? [] : ['required' => $required]);

            return 'GET' === $method
                ? new OperationDescription($method, $title, $description, $schema, queryStyles: $styles)
                : new OperationDescription($method, $title, $description, BodySchema::close($schema, $method, jsonLd: false), 'DELETE' === $method ? null : self::DEFAULT_ENCODING, array_keys($query), $styles);
        }

        [$schema, $mediaType] = $body;
        $properties = (array) ($schema['properties'] ?? []);
        $query = 'object' === ($schema['type'] ?? null) ? array_diff_key($query, $properties) : [];
        if ([] !== $query) {
            $schema['properties'] = $properties + $query;
            $merged = [];
            $listed = [];
            foreach ((array) ($schema['required'] ?? []) as $name) {
                if (!isset($listed[$name])) {
                    $listed[$name] = true;
                    $merged[] = $name;
                }
            }

            foreach ($required as $name) {
                if (isset($query[$name]) && !isset($listed[$name])) {
                    $listed[$name] = true;
                    $merged[] = $name;
                }
            }

            if ([] !== $merged) {
                $schema['required'] = $merged;
            }
        }

        return new OperationDescription($method, $title, $description, $schema, $mediaType, array_keys($query), array_intersect_key($styles, $query));
    }

    /**
     * @return array{array<string, mixed>, list<string>, array<string, QueryParameterStyle>} the schema of each query parameter by name, the required names, and the style of each
     */
    private function queryParameters(\stdClass $operation, \stdClass $pathItem): array
    {
        $properties = [];
        $required = [];
        $styles = [];
        $seen = [];

        foreach ([...(array) ($operation->parameters ?? []), ...(array) ($pathItem->parameters ?? [])] as $parameter) {
            $parameter = $this->document->dereference($parameter);
            $name = $parameter->name ?? null;
            $in = $parameter->in ?? null;
            if (!\is_string($name) || !\is_string($in) || isset($seen[$in . ' ' . $name])) {
                continue;
            }

            $seen[$in . ' ' . $name] = true;
            if ('query' !== $in) {
                continue;
            }

            $properties[$name] = $this->document->resolve($parameter->schema ?? new \stdClass());
            // a style the specification does not define for a query parameter leaves the parameter without one
            if (null !== $style = QueryStyle::tryFrom(\is_string($parameter->style ?? null) ? $parameter->style : QueryStyle::Form->value)) {
                $styles[$name] = new QueryParameterStyle($style, \is_bool($parameter->explode ?? null) ? $parameter->explode : null);
            }
            if (true === ($parameter->required ?? false)) {
                $required[] = $name;
            }
        }

        return [$properties, $required, $styles];
    }

    /**
     * @return array{array<string, mixed>, string}|null null when the operation declares no request body
     */
    private function bodySchema(mixed $requestBody, string $method): ?array
    {
        $content = $this->document->resolve($this->document->dereference($requestBody))->content ?? null;
        $mediaTypes = [];
        $offered = [];
        foreach ($content instanceof \stdClass ? array_keys(get_object_vars($content)) : [] as $type) {
            $mediaTypes[] = (string) $type;
            $offered[$type] = true;
        }

        $mediaType = $mediaTypes[0] ?? null;
        foreach ([...(null === $this->preferredMediaType ? [] : [$this->preferredMediaType]), ...self::PREFERRED_MEDIA_TYPES] as $preferred) {
            if (isset($offered[$preferred])) {
                $mediaType = $preferred;
                break;
            }
        }

        if (null === $mediaType) {
            return null;
        }

        $schema = $content->{$mediaType}->schema ?? null;
        if (!$schema instanceof \stdClass) {
            return [['type' => 'object', 'properties' => new \stdClass()], $mediaType];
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
        $dropped = [];
        foreach (get_object_vars($properties) as $name => $property) {
            if (true === ($property->readOnly ?? false)) {
                $dropped[$name] = true;

                continue;
            }

            $kept->{$name} = $property;
        }

        if ([] !== $dropped && \is_array($schema['required'] ?? null)) {
            $required = [];
            foreach ($schema['required'] as $name) {
                if (!(\is_string($name) || \is_int($name)) || !isset($dropped[$name])) {
                    $required[] = $name;
                }
            }

            $schema['required'] = $required;
        }

        return $kept;
    }
}
