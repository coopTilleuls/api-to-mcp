<?php

declare(strict_types=1);

namespace ApiToMcp\JsonLd;

use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\Mcp\Format\LinkHeader;
use ML\JsonLD\DocumentLoaderInterface;
use ML\JsonLD\RemoteDocument;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Loads the remote documents of a JSON-LD expansion, contexts mostly. The well-known contexts of other origins are bundled
 * copies, the upstream client refusing any origin but its own. A loaded document is kept by URL and by the upstream
 * credential of the caller, in the cache and for the request: the processor asks for it again on every expansion.
 */
final class HttpClientDocumentLoader implements DocumentLoaderInterface, ResetInterface
{
    private const string CONTEXT_REL = 'http://www.w3.org/ns/json-ld#context';
    private const string DIRECTORY = __DIR__ . '/../../config/jsonld/';

    /**
     * https://www.w3.org/ns/hydra/context.jsonld and https://schema.org/docs/jsonldcontext.jsonld.
     */
    private const array BUNDLED = [
        'http://www.w3.org/ns/hydra/context.jsonld' => 'hydra-context.jsonld',
        'https://www.w3.org/ns/hydra/context.jsonld' => 'hydra-context.jsonld',
        'http://schema.org' => 'schema.org-context.jsonld',
        'http://schema.org/' => 'schema.org-context.jsonld',
        'https://schema.org' => 'schema.org-context.jsonld',
        'https://schema.org/' => 'schema.org-context.jsonld',
        'http://schema.org/docs/jsonldcontext.jsonld' => 'schema.org-context.jsonld',
        'https://schema.org/docs/jsonldcontext.jsonld' => 'schema.org-context.jsonld',
        'http://schema.org/docs/jsonldcontext.json' => 'schema.org-context.jsonld',
        'https://schema.org/docs/jsonldcontext.json' => 'schema.org-context.jsonld',
    ];

    /** @var array<string, string> file => content, the same for every caller */
    private array $bundled = [];

    /** @var array<string, array{string, ?string}> cache key => content and context URL */
    private array $loaded = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly UpstreamAuthorization $credentials,
        private readonly int $ttl = 300,
    ) {
    }

    /**
     * The document is decoded on every load: the processor alters the contexts it is given.
     */
    public function loadDocument($url): RemoteDocument
    {
        if (isset(self::BUNDLED[$url])) {
            $file = self::BUNDLED[$url];

            return new RemoteDocument($url, json_decode($this->bundled[$file] ??= (string) file_get_contents(self::DIRECTORY . $file), false, 512, \JSON_THROW_ON_ERROR), 'application/ld+json');
        }

        $key = 'jsonld_document.' . hash('xxh128', $url) . $this->credentials->cacheScope();
        [$content, $contextUrl] = $this->loaded[$key] ??= $this->cache->get($key, function (ItemInterface $item) use ($url): array {
            $item->expiresAfter($this->ttl);

            return $this->fetch($url);
        });

        return new RemoteDocument($url, json_decode($content, false, 512, \JSON_THROW_ON_ERROR), 'application/ld+json', $contextUrl);
    }

    public function reset(): void
    {
        $this->loaded = [];
    }

    /**
     * @return array{string, ?string}
     */
    private function fetch(string $url): array
    {
        $response = $this->httpClient->request('GET', $url, [
            'headers' => ['Accept' => 'application/ld+json, application/json;q=0.9'],
        ]);
        $content = $response->getContent();
        $contextUrl = LinkHeader::find($response, self::CONTEXT_REL);

        return [$content, null === $contextUrl ? null : LinkHeader::absolute($contextUrl, (string) $response->getInfo('url'))];
    }
}
