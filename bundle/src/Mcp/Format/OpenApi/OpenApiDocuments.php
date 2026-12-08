<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format\OpenApi;

use ApiToMcp\Http\UpstreamAuthorization;
use ApiToMcp\Mcp\Format\LinkHeader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * OpenAPI documents, found through the response's RFC 8631 service-desc link or OPENAPI_DOCUMENT_URL, and
 * cached by URL and by the upstream credential of the caller like ApiDocumentation.
 */
final readonly class OpenApiDocuments
{
    private const string ACCEPT = 'application/vnd.oai.openapi+json, application/vnd.openapi+json, application/json;q=0.9, application/yaml;q=0.8';

    public function __construct(
        #[Autowire(service: 'upstream.client')]
        private HttpClientInterface $client,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private UpstreamAuthorization $credentials,
        #[Autowire(env: 'OPENAPI_DOCUMENT_URL')]
        private string $configuredUrl = '',
        private int $ttl = 300,
    ) {
    }

    public function forResponse(ResponseInterface $response): ?OpenApiDocument
    {
        $linked = LinkHeader::find($response, 'service-desc');

        return null === $linked ? $this->configured() : $this->load($linked);
    }

    public function configured(): ?OpenApiDocument
    {
        return '' === $this->configuredUrl ? null : $this->load($this->configuredUrl);
    }

    private function load(string $url): ?OpenApiDocument
    {
        try {
            $json = $this->cache->get('openapi_doc.' . hash('xxh128', $url) . $this->credentials->cacheScope(), function (ItemInterface $item) use ($url): string {
                $item->expiresAfter($this->ttl);
                $content = $this->client->request('GET', $url, ['headers' => ['Accept' => self::ACCEPT]])->getContent();
                $document = str_starts_with(ltrim($content), '{')
                    ? json_decode($content, false, 512, \JSON_THROW_ON_ERROR)
                    : Yaml::parse($content, Yaml::PARSE_OBJECT_FOR_MAP);

                if (!$document instanceof \stdClass || !\is_string($document->openapi ?? null)) {
                    throw new \UnexpectedValueException('Not an OpenAPI 3 document.');
                }

                return json_encode($document, \JSON_THROW_ON_ERROR);
            });
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to fetch the OpenAPI document', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        return new OpenApiDocument(json_decode($json, false, 512, \JSON_THROW_ON_ERROR));
    }
}
