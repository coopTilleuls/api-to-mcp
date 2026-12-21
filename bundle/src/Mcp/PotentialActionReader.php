<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\JsonLd\JsonLdNode;
use ApiToMcp\Mcp\Format\LinkHeader;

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
    public function read(JsonLdDocument $doc, string $base): array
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
            $url = LinkHeader::resolve($url, $base);
            $encodingType = $target->value(self::SCHEMA . 'encodingType');

            $actions[] = new ResourceAction(
                name: $name,
                target: $url,
                method: $method,
                description: \is_string($description) ? $description : "{$name} ({$method})",
                inputSchema: BodySchema::close(self::inputSchema($node), $method),
                encodingType: \is_string($encodingType) ? $encodingType : null,
                templateVariables: UriTemplate::variables($url),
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
     * The input is named by the "name" of its hint, the variable of the URL template, and by the property otherwise.
     *
     * @return array<string, mixed>
     */
    private static function inputSchema(JsonLdNode $action): array
    {
        $properties = [];
        $required = [];

        foreach ([$action, $action->first(self::SCHEMA . 'result'), $action->first(self::SCHEMA . 'object')] as $node) {
            if (null === $node) {
                continue;
            }

            foreach (get_object_vars($node->raw()) as $key => $values) {
                if (!str_ends_with($key, self::INPUT_SUFFIX)) {
                    continue;
                }

                [$name, $isRequired] = self::input($node, $key);
                $property = $name ?? substr(self::localName($key), 0, -\strlen(self::INPUT_SUFFIX));
                $properties[$property] = new \stdClass();
                if ($isRequired) {
                    $required[$property] = true;
                }
            }
        }

        $schema = ['type' => 'object', 'properties' => [] === $properties ? new \stdClass() : $properties];
        if ([] !== $required) {
            $schema['required'] = array_keys($required);
        }

        return $schema;
    }

    /**
     * The hint is the text shorthand ("required name=q") or a PropertyValueSpecification.
     *
     * @return array{?string, bool}
     */
    private static function input(JsonLdNode $node, string $key): array
    {
        $hint = $node->value($key);
        if (\is_string($hint)) {
            $name = null;
            $isRequired = false;
            foreach (preg_split('/\s+/', $hint, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
                if ('required' === $token) {
                    $isRequired = true;
                } elseif (str_starts_with($token, 'name=') && '' !== substr($token, 5)) {
                    $name = substr($token, 5);
                }
            }

            return [$name, $isRequired];
        }

        $specification = $node->first($key);
        $name = $specification?->value(self::SCHEMA . 'valueName');

        return [\is_string($name) && '' !== $name ? $name : null, true === $specification?->value(self::SCHEMA . 'valueRequired')];
    }
}
