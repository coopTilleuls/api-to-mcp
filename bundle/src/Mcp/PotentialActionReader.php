<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\JsonLd\JsonLdNode;

/**
 * Reads schema.org potentialAction nodes (https://schema.org/docs/actions.html) of a resource.
 */
final class PotentialActionReader
{
    private const string SCHEMA = 'https://schema.org/';
    private const string INPUT_SUFFIX = '-input';

    /**
     * @return list<ResourceAction>
     */
    public function read(JsonLdDocument $doc): array
    {
        $actions = [];
        $seen = [];

        foreach ($doc->first()?->all(self::SCHEMA . 'potentialAction') ?? [] as $node) {
            $name = self::name($node);
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            if ($seen[$name] > 1) {
                $name .= '_' . $seen[$name];
            }

            $description = $node->value(self::SCHEMA . 'description');
            $target = $node->first(self::SCHEMA . 'target');
            $url = $target?->value(self::SCHEMA . 'urlTemplate');
            $method = $target?->value(self::SCHEMA . 'httpMethod');
            if (!\is_string($url) || !\is_string($method)) {
                $actions[] = ResourceAction::unavailable($name, \is_string($description) ? $description : null);

                continue;
            }

            $method = strtoupper($method);
            $encodingType = $target->value(self::SCHEMA . 'encodingType');

            $actions[] = new ResourceAction(
                name: $name,
                target: $url,
                method: $method,
                description: \is_string($description) ? $description : "{$name} ({$method})",
                inputSchema: BodySchema::close(self::inputSchema($node), $method),
                encodingType: \is_string($encodingType) ? $encodingType : null,
            );
        }

        return $actions;
    }

    private static function name(JsonLdNode $node): string
    {
        $type = $node->types()[0] ?? 'Action';
        $local = self::localName($type);
        $verb = preg_replace('/Action$/', '', $local) ?: 'action';

        return strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $verb));
    }

    /**
     * The expander is JSON-LD 1.0 and ignores the scoped context of potentialAction, so terms may land in the API vocabulary.
     */
    private static function localName(string $iri): string
    {
        return false === ($position = strrpos(strtr($iri, '#', '/'), '/')) ? $iri : substr($iri, $position + 1);
    }

    /**
     * Property-input hints sit on the action, or on its result or object when the input is the resource itself.
     *
     * @return array<string, mixed>
     */
    private static function inputSchema(JsonLdNode $action): array
    {
        $properties = [];
        $required = [];

        foreach ([$action, $action->first(self::SCHEMA . 'result'), $action->first(self::SCHEMA . 'object')] as $node) {
            foreach (array_keys(get_object_vars($node?->raw() ?? new \stdClass())) as $key) {
                if (!str_ends_with($key, self::INPUT_SUFFIX)) {
                    continue;
                }

                $property = substr(self::localName($key), 0, -\strlen(self::INPUT_SUFFIX));
                $properties[$property] = new \stdClass();

                $hint = $node->value($key);
                if (\is_string($hint) && \in_array('required', explode(' ', $hint), true)) {
                    $required[] = $property;
                }
            }
        }

        $schema = ['type' => 'object', 'properties' => [] === $properties ? new \stdClass() : $properties];
        if ([] !== $required) {
            $schema['required'] = $required;
        }

        return $schema;
    }
}
