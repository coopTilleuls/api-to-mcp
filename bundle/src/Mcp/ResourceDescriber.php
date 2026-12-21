<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\Mcp\Format\LinkHeader;
use ApiToMcp\Mcp\Format\ResourceFormat;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads a resource and describes what can be done with it, from the request alone: the first format
 * that supports the response describes it. The links of its Link header are added whatever the format.
 */
final readonly class ResourceDescriber
{
    /**
     * Relation types of the Link header that lead an agent nowhere: the descriptions the gateway reads itself,
     * what a browser is told to fetch, and the Mercure hub, which is subscribed to and not read.
     */
    private const array NOT_NAVIGATION = [
        'service-desc' => true, 'http://www.w3.org/ns/hydra/core#apidocumentation' => true, 'http://www.w3.org/ns/json-ld#context' => true,
        'preload' => true, 'modulepreload' => true, 'prefetch' => true, 'preconnect' => true, 'dns-prefetch' => true, 'prerender' => true, 'stylesheet' => true, 'icon' => true, 'manifest' => true,
        'mercure' => true,
    ];

    /**
     * @param iterable<ResourceFormat> $formats
     */
    public function __construct(
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private HttpClientInterface $upstreamClient,
        #[AutowireIterator(ResourceFormat::class)]
        private iterable $formats,
    ) {
    }

    public function describe(string $uri): DescribedResource
    {
        $response = $this->upstreamClient->request('GET', $uri);
        $content = $response->getContent(false);

        $body = null;
        $invalid = null;
        if ($response->getStatusCode() < 300) {
            try {
                $decoded = json_decode($content, false, 512, \JSON_THROW_ON_ERROR);
                $body = $decoded instanceof \stdClass || \is_array($decoded) ? $decoded : null;
            } catch (\JsonException $e) {
                $invalid = $e;
            }
        }

        foreach ($this->formats as $format) {
            if ($format->supports($response, $body)) {
                return self::withHeaderLinks($format->describe($uri, $response, $body), $response);
            }
        }

        // a format may describe an error answer, so an HTTP error surfaces only now
        $response->getContent();
        if (null !== $invalid) {
            throw $invalid;
        }

        if (null === $body) {
            throw new \UnexpectedValueException("{$uri} did not answer a JSON object or array.");
        }

        return self::withHeaderLinks(new DescribedResource($uri, $body, []), $response);
    }

    /**
     * One link per relation type and target: a link the representation already has only takes a title it lacks.
     */
    private static function withHeaderLinks(DescribedResource $described, ResponseInterface $response): DescribedResource
    {
        $base = (string) $response->getInfo('url');
        $links = $described->links;
        $known = [];
        foreach ($links as $index => $link) {
            $known[self::key($link->rel, $link->uri, $base)] ??= $index;
        }

        foreach (LinkHeader::parse($response) as $webLink) {
            foreach ($webLink->relations as $rel) {
                if (isset(self::NOT_NAVIGATION[$rel])) {
                    continue;
                }

                $id = self::key($rel, $webLink->target, $base);
                if ('self' === $rel && $id === self::key($rel, $base, $base)) {
                    continue;
                }

                $index = $known[$id] ?? null;
                if (null === $index) {
                    $known[$id] = \count($links);
                    $links[] = new ResourceLink($rel, $webLink->target, $webLink->title());
                } elseif (null === $links[$index]->title && null !== $webLink->title()) {
                    $links[$index] = new ResourceLink($links[$index]->rel, $links[$index]->uri, $webLink->title());
                }
            }
        }

        return $links === $described->links ? $described : $described->withLinks($links);
    }

    private static function key(string $rel, string $uri, string $base): string
    {
        return strtolower($rel) . ' ' . LinkHeader::absolute($uri, $base);
    }
}
