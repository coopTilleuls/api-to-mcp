<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\JsonLdDocument;
use ApiToMcp\Mcp\Format\LinkHeader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Expanded docs.jsonld, cached by URL and by the upstream credential of the caller, so a document
 * fetched with one credential is never served to another.
 */
final readonly class ApiDocumentation
{
    private const string LINK_REL = 'http://www.w3.org/ns/hydra/core#apiDocumentation';

    public function __construct(
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private HttpClientInterface $upstreamClient,
        private Expander $expander,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private UpstreamAuthorization $credentials,
        private int $ttl = 300,
    ) {
    }

    public function forResponse(ResponseInterface $response): ?JsonLdDocument
    {
        $url = self::linkedFrom($response);
        if (null === $url) {
            return null;
        }

        try {
            $expanded = $this->cache->get('api_docs.' . hash('xxh128', $url) . $this->credentials->cacheScope(), function (ItemInterface $item) use ($url): string {
                $item->expiresAfter($this->ttl);
                $compact = json_decode($this->upstreamClient->request('GET', $url)->getContent(), false, 512, \JSON_THROW_ON_ERROR);

                return json_encode($this->expander->expand($compact)->toExpandedArray(), \JSON_THROW_ON_ERROR);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to fetch/expand API documentation', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        return JsonLdDocument::fromExpanded(json_decode($expanded, false, 512, \JSON_THROW_ON_ERROR));
    }

    public static function linkedFrom(ResponseInterface $response): ?string
    {
        return LinkHeader::find($response, self::LINK_REL);
    }
}
