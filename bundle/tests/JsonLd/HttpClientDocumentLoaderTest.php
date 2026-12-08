<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\JsonLd;

use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class HttpClientDocumentLoaderTest extends TestCase
{
    public function testTheContextLinkIsTheOneWithTheJsonLdContextRelation(): void
    {
        $loader = new HttpClientDocumentLoader(new MockHttpClient(new MockResponse('{}', ['response_headers' => ['link' => '<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation", </contexts/Book>; rel="http://www.w3.org/ns/json-ld#context"']]), 'https://localhost'));

        $this->assertSame('https://localhost/contexts/Book', $loader->loadDocument('https://localhost/books/1')->contextUrl);
    }
}
