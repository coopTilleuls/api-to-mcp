<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\Mcp\Format\LinkHeader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The API documentation, expanded and indexed, cached by URL and by the upstream credential of the caller, so a document
 * fetched with one credential is never served to another. Kept for the request once read from the cache.
 */
final class ApiDocumentation implements ResetInterface
{
    private const string LINK_REL = 'http://www.w3.org/ns/hydra/core#apiDocumentation';

    /** @var array<string, HydraDocumentation> by cache key */
    private array $loaded = [];

    public function __construct(
        #[Autowire(service: 'api_to_mcp.upstream_client')]
        private readonly HttpClientInterface $upstreamClient,
        private readonly Expander $expander,
        private readonly HydraResponseParser $parser,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly UpstreamAuthorization $credentials,
        private readonly int $ttl = 300,
    ) {
    }

    public function forResponse(ResponseInterface $response): ?HydraDocumentation
    {
        $url = self::linkedFrom($response);

        return null === $url ? null : $this->forUrl($url);
    }

    public function forUrl(string $url): ?HydraDocumentation
    {
        $key = 'hydra_docs.' . hash('xxh128', $url) . $this->credentials->cacheScope();
        if (isset($this->loaded[$key])) {
            return $this->loaded[$key];
        }

        try {
            return $this->loaded[$key] = $this->cache->get($key, function (ItemInterface $item) use ($url): HydraDocumentation {
                $item->expiresAfter($this->ttl);
                $response = $this->upstreamClient->request('GET', $url);
                $compact = json_decode($response->getContent(), false, 512, \JSON_THROW_ON_ERROR);

                return $this->parser->index($this->expander->expand($compact, (string) $response->getInfo('url')));
            });
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to fetch/expand API documentation', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function reset(): void
    {
        $this->loaded = [];
    }

    public static function linkedFrom(ResponseInterface $response): ?string
    {
        return LinkHeader::find($response, self::LINK_REL);
    }
}
