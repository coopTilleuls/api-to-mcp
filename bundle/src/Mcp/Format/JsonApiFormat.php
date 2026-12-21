<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceLink;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * JSON:API 1.1 documents (https://jsonapi.org/format/1.1/). The format carries links and says nothing of what a
 * resource allows: "a server MAY allow resources of a given type to be created", modified or deleted. Operations
 * and actions are the ones an OpenAPI description gives for the path, and without one only the read is offered.
 * A member of a collection is linked when it has a self link: no URL is derived from type and id.
 */
#[AsTaggedItem(priority: 15)]
final readonly class JsonApiFormat implements ResourceFormat
{
    private const string MEDIA_TYPE = 'application/vnd.api+json';

    public function __construct(private OpenApiFormat $openApi)
    {
    }

    public static function mediaTypes(): array
    {
        return [self::MEDIA_TYPE => false];
    }

    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool
    {
        return self::MEDIA_TYPE === MediaType::of($response) && ($body instanceof \stdClass || (null === $body && $response->getStatusCode() >= 400));
    }

    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource
    {
        $described = $this->openApi->supports($response, $body) ? $this->openApi->describe($uri, $response, $body, self::MEDIA_TYPE) : null;
        if (!$body instanceof \stdClass) {
            return $described ?? throw self::error($response);
        }

        $read = (string) $response->getInfo('url');
        $links = self::links($body->links ?? null, $read);
        $data = $body->data ?? null;

        if ($data instanceof \stdClass) {
            $links = [...$links, ...self::links($data->links ?? null, $read)];
            foreach (get_object_vars(($data->relationships ?? null) instanceof \stdClass ? $data->relationships : new \stdClass()) as $name => $relationship) {
                $links = [...$links, ...self::links($relationship->links ?? null, $read, (string) $name)];
            }
        }

        foreach (\is_array($data) ? $data : [] as $member) {
            if (null !== $self = self::link('item', $member->links->self ?? null, $read)) {
                $links[] = $self;
            }
        }

        // The description finds the members of a list by their id, which JSON:API does not make a URL.
        foreach ($described->links ?? [] as $link) {
            if ('item' !== $link->rel) {
                $links[] = $link;
            }
        }

        return new DescribedResource(
            uri: $uri,
            resource: $body,
            operations: $described?->operations ?: [new OperationDescription('GET', null, '', ['type' => 'object', 'properties' => new \stdClass()])],
            actions: $described->actions ?? [],
            links: $links,
        );
    }

    /**
     * @param string      $read         the URI that was read: a self link to it is not a link
     * @param string|null $relationship the relationship whose links object this is, which labels its links
     *
     * @return list<ResourceLink>
     */
    private static function links(mixed $links, string $read, ?string $relationship = null): array
    {
        $resourceLinks = [];
        foreach ($links instanceof \stdClass ? get_object_vars($links) : [] as $name => $value) {
            $title = match (true) {
                null === $relationship => null,
                'related' === $name => $relationship,
                default => "{$relationship} relationship",
            };

            $link = self::link((string) $name, $value, $read, $title);
            if (null !== $link && !('self' === $link->rel && LinkHeader::absolute($link->uri, $read) === $read)) {
                $resourceLinks[] = $link;
            }
        }

        return $resourceLinks;
    }

    /**
     * A link is a URI-reference, a link object, or null when it does not exist.
     */
    private static function link(string $name, mixed $value, string $read, ?string $title = null): ?ResourceLink
    {
        $href = $value instanceof \stdClass ? $value->href ?? null : $value;
        if (!\is_string($href) || '' === $href) {
            return null;
        }

        $rel = $value instanceof \stdClass && \is_string($value->rel ?? null) ? $value->rel : $name;

        return new ResourceLink($rel, LinkHeader::resolve($href, $read), $value instanceof \stdClass && \is_string($value->title ?? null) ? $value->title : $title);
    }

    /**
     * The members of the error objects a model can act on; an answer that is not an error document keeps the client's error.
     */
    private static function error(ResponseInterface $response): \Throwable
    {
        $errors = json_decode($response->getContent(false))->errors ?? null;
        $lines = [];
        foreach (\is_array($errors) ? $errors : [] as $error) {
            $source = $error->source->pointer ?? $error->source->parameter ?? null;
            $parts = [];
            foreach ([$error->title ?? null, $error->detail ?? null] as $part) {
                if (\is_string($part)) {
                    $parts[] = $part;
                }
            }

            $line = implode(': ', $parts);
            if ('' !== $line) {
                $lines[] = $line . (\is_string($source) ? " ({$source})" : '');
            }
        }

        if ([] === $lines) {
            try {
                $response->getContent();
            } catch (ExceptionInterface $e) {
                return $e;
            }
        }

        return new \RuntimeException("HTTP {$response->getStatusCode()} from the API: " . implode('; ', $lines));
    }
}
