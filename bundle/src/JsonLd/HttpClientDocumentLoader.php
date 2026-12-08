<?php

declare(strict_types=1);

namespace ApiToMcp\JsonLd;

use ApiToMcp\Mcp\Format\LinkHeader;
use ML\JsonLD\DocumentLoaderInterface;
use ML\JsonLD\RemoteDocument;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Loads remote JSON-LD documents using Symfony HttpClient.
 *
 * Replaces sweetrdf/json-ld's built-in FileGetContentsLoader which uses
 * file_get_contents() and triggers PHP 8.4 $http_response_header deprecations.
 */
final class HttpClientDocumentLoader implements DocumentLoaderInterface
{
    private const string CONTEXT_REL = 'http://www.w3.org/ns/json-ld#context';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function loadDocument($url): RemoteDocument
    {
        $response = $this->httpClient->request('GET', $url, [
            'headers' => [
                'Accept' => 'application/ld+json, application/json;q=0.9',
            ],
        ]);

        $content = $response->getContent();
        $document = json_decode($content);

        $contextUrl = LinkHeader::find($response, self::CONTEXT_REL);

        return new RemoteDocument($url, $document, 'application/ld+json', null === $contextUrl ? null : LinkHeader::absolute($contextUrl, (string) $response->getInfo('url')));
    }
}
