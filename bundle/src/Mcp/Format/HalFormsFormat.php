<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use ApiToMcp\Mcp\BodySchema;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * HAL links and HAL-FORMS templates (https://rwcbook.github.io/hal-forms/). A template absent from the
 * representation is an action the resource does not offer: HAL-FORMS has no "unavailable" convention.
 * Plain HAL says nothing of methods: OPTIONS is asked what the resource and its links allow. A HAL-FORMS
 * answer is never probed, its templates being the whole truth even when it has none.
 */
#[AsTaggedItem(priority: 20)]
final class HalFormsFormat implements ResourceFormat
{
    private const string HAL_FORMS = 'application/prs.hal-forms+json';
    private const array FORMATS = ['date' => 'date', 'datetime-local' => 'date-time', 'email' => 'email', 'url' => 'uri'];
    private const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private readonly ?HttpClientInterface $client = null,
    ) {
    }

    public static function mediaTypes(): array
    {
        return [self::HAL_FORMS => true, 'application/hal+json' => false];
    }

    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool
    {
        return $body instanceof \stdClass && isset(self::mediaTypes()[MediaType::of($response) ?? '']);
    }

    private static function withoutTemplates(\stdClass $links): \stdClass
    {
        $kept = new \stdClass();
        foreach (get_object_vars($links) as $rel => $link) {
            if (\is_array($link)) {
                $remaining = [];
                foreach ($link as $one) {
                    if (!self::isTemplated($one)) {
                        $remaining[] = $one;
                    }
                }

                if ([] === $remaining) {
                    continue;
                }

                $link = $remaining;
            } elseif (self::isTemplated($link)) {
                continue;
            }

            $kept->{$rel} = $link;
        }

        return $kept;
    }

    private static function isTemplated(mixed $link): bool
    {
        return $link instanceof \stdClass && true === ($link->templated ?? false);
    }

    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource
    {
        \assert($body instanceof \stdClass);
        $base = (string) $response->getInfo('url');
        $links = $body->_links ?? null;
        $selfHref = self::href($links instanceof \stdClass ? $links->self ?? null : null);
        $self = null === $selfHref ? $uri : LinkHeader::resolve($selfHref, $base);

        $resource = clone $body;
        unset($resource->_templates);
        if ($links instanceof \stdClass) {
            // Their variables are on the GET operation or in `links`: a raw template in the body gets read as a URI.
            $resource->_links = self::withoutTemplates($links);
        }

        $queryParameters = [];
        $resourceLinks = $links instanceof \stdClass ? self::links($links, strtok($self, '?') ?: $self, $base, $queryParameters) : [];

        $operations = [new OperationDescription('GET', null, '', ['type' => 'object', 'properties' => [] === $queryParameters ? new \stdClass() : $queryParameters])];
        $actions = self::actions($body->_templates ?? null, $self, $base);

        if (null !== $this->client && !property_exists($body, '_templates') && self::HAL_FORMS !== MediaType::of($response)) {
            $uris = [$self];
            foreach ($resourceLinks as $link) {
                $uris[] = $link->uri;
            }

            $allowed = $this->allowedMethods($uris);
            foreach ($allowed[$self] ?? [] as $method) {
                if ('GET' !== $method) {
                    $operations[] = new OperationDescription($method, null, '', self::openSchema(), 'application/json');
                }
            }

            $actionNames = [];
            foreach ($actions as $action) {
                $actionNames[$action->name] = true;
            }

            foreach ($resourceLinks as $index => $link) {
                $methods = $allowed[$link->uri] ?? [];
                if (1 !== \count($methods) || 'GET' === $methods[0] || isset($actionNames[$link->rel])) {
                    continue;
                }

                $actionNames[$link->rel] = true;
                $actions[] = new ResourceAction($link->rel, $link->uri, $methods[0], $link->title ?? $link->rel, self::openSchema(), 'application/json');
                unset($resourceLinks[$index]);
            }
        }

        return new DescribedResource(
            uri: $self,
            resource: $resource,
            operations: $operations,
            actions: $actions,
            links: array_values($resourceLinks),
        );
    }

    /**
     * Asked on every read: what a resource allows may depend on its state.
     *
     * @param list<string> $uris
     *
     * @return array<string, list<string>> the methods of the Allow header each URI answered to OPTIONS; no entry when it gave none
     */
    private function allowedMethods(array $uris): array
    {
        $responses = [];
        foreach ($uris as $uri) {
            if (isset($responses[$uri])) {
                continue;
            }

            try {
                $response = $this->client?->request('OPTIONS', $uri);
                if (null !== $response) {
                    $responses[$uri] = $response;
                }
            } catch (TransportExceptionInterface) {
            }
        }

        $allowed = [];
        foreach ($responses as $uri => $response) {
            try {
                $allow = $response->getStatusCode() < 300 ? $response->getHeaders(false)['allow'] ?? [] : [];
            } catch (TransportExceptionInterface) {
                continue;
            }

            if ([] !== $allow) {
                $offered = [];
                foreach (explode(',', implode(',', $allow)) as $method) {
                    $offered[strtoupper(trim($method))] = true;
                }

                $methods = [];
                foreach (self::METHODS as $method) {
                    if (isset($offered[$method])) {
                        $methods[] = $method;
                    }
                }

                $allowed[$uri] = $methods;
            }
        }

        return $allowed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function openSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    /**
     * @return list<ResourceAction>
     */
    private static function actions(mixed $templates, string $self, string $base): array
    {
        $actions = [];
        $seen = [];

        foreach ($templates instanceof \stdClass ? get_object_vars($templates) : [] as $key => $template) {
            if (!$template instanceof \stdClass) {
                continue;
            }

            $method = strtoupper(self::string($template->method ?? null) ?? 'GET');
            $title = self::string($template->title ?? null);
            $name = 'default' === $key ? (SnakeCase::of($title ?? '') ?: strtolower($method)) : (string) $key;
            $seen[$name] = ($seen[$name] ?? 0) + 1;
            if ($seen[$name] > 1) {
                $name .= '_' . $seen[$name];
            }

            $target = self::string($template->target ?? null);
            $actions[] = new ResourceAction(
                name: $name,
                target: null === $target ? $self : LinkHeader::resolve($target, $base),
                method: $method,
                description: $title ?? $name,
                inputSchema: self::inputSchema($template->properties ?? null, $method),
                encodingType: self::string($template->contentType ?? null) ?? 'application/json',
            );
        }

        return $actions;
    }

    /**
     * @return array<string, mixed>
     */
    private static function inputSchema(mixed $templateProperties, string $method): array
    {
        $properties = [];
        $required = [];

        foreach (\is_array($templateProperties) ? $templateProperties : [] as $property) {
            $name = self::string($property->name ?? null);
            if (null === $name || true === ($property->readOnly ?? false)) {
                continue;
            }

            $properties[$name] = self::property($property);
            if (true === ($property->required ?? false)) {
                $required[] = $name;
            }
        }

        $schema = ['type' => 'object', 'properties' => [] === $properties ? new \stdClass() : $properties];
        if ([] !== $required) {
            $schema['required'] = $required;
        }

        return BodySchema::close($schema, $method, jsonLd: false);
    }

    /**
     * @return array<string, mixed>
     */
    private static function property(\stdClass $property): array
    {
        $type = strtolower(self::string($property->type ?? null) ?? 'text');
        $schema = ['type' => match ($type) {
            'number', 'range' => 'number',
            'checkbox' => 'boolean',
            default => 'string',
        }];

        if (isset(self::FORMATS[$type])) {
            $schema['format'] = self::FORMATS[$type];
        }

        $inline = $property->options->inline ?? null;
        if (\is_array($inline) && [] !== $inline) {
            $options = [];
            foreach ($inline as $option) {
                $options[] = $option instanceof \stdClass ? $option->value ?? null : $option;
            }

            $schema['enum'] = $options;
        }

        if (null !== $prompt = self::string($property->prompt ?? null)) {
            $schema['description'] = $prompt;
        }

        foreach (['min' => 'minimum', 'max' => 'maximum', 'minLength' => 'minLength', 'maxLength' => 'maxLength'] as $from => $to) {
            if (\is_int($property->{$from} ?? null) || \is_float($property->{$from} ?? null)) {
                $schema[$to] = $property->{$from};
            }
        }

        if (null !== $regex = self::string($property->regex ?? null)) {
            $schema['pattern'] = $regex;
        }

        return $schema;
    }

    /**
     * @param array<string, array{type: string}> $queryParameters filled with the variables of the templated links that point at the resource itself
     *
     * @return list<ResourceLink>
     */
    private static function links(\stdClass $links, string $selfPath, string $base, array &$queryParameters): array
    {
        $resourceLinks = [];

        foreach (get_object_vars($links) as $rel => $value) {
            if ('curies' === $rel) {
                continue;
            }

            foreach (\is_array($value) ? $value : [$value] as $link) {
                if (!$link instanceof \stdClass || null === $href = self::string($link->href ?? null)) {
                    continue;
                }

                if (true !== ($link->templated ?? false)) {
                    if ('self' !== $rel) {
                        $resourceLinks[] = new ResourceLink((string) $rel, LinkHeader::resolve($href, $base), self::string($link->title ?? null));
                    }

                    continue;
                }

                if (null === $template = self::queryTemplate($href)) {
                    continue;
                }

                [$path, $variables] = $template;
                $path = LinkHeader::resolve($path, $base);
                if ($path === $selfPath) {
                    foreach ($variables as $variable) {
                        $queryParameters[$variable] ??= ['type' => 'string'];
                    }

                    continue;
                }

                $resourceLinks[] = new ResourceLink((string) $rel, $path, self::string($link->title ?? null) ?? 'Accepts query parameters: ' . implode(', ', $variables));
            }
        }

        return $resourceLinks;
    }

    /**
     * Only a literal path followed by one form-style query expression ({?a,b} or {&a,b}) is understood.
     * RFC 6570 has no bracket in a variable name, API Platform writes its PHP-style filters that way (order[title], tags[]).
     *
     * @return array{string, non-empty-list<string>}|null the literal path and the variable names
     */
    private static function queryTemplate(string $href): ?array
    {
        if (1 !== preg_match('/^([^{}]*)\{[?&]([^{}]+)\}$/', $href, $matches)) {
            return null;
        }

        $variables = [];
        foreach (explode(',', $matches[2]) as $variable) {
            $variable = rtrim($variable, '*');
            if (1 !== preg_match('/^\w+(?:\[\w*\])*$/', $variable)) {
                return null;
            }
            $variables[] = $variable;
        }

        return [strtok($matches[1], '?') ?: $matches[1], $variables];
    }

    private static function href(mixed $link): ?string
    {
        $link = \is_array($link) ? $link[0] ?? null : $link;

        return $link instanceof \stdClass && true !== ($link->templated ?? false) ? self::string($link->href ?? null) : null;
    }

    private static function string(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
