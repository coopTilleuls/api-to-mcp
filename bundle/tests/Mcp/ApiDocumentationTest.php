<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Mcp\ApiDocumentation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ApiDocumentationTest extends TestCase
{
    private const string REL = 'http://www.w3.org/ns/hydra/core#apiDocumentation';

    public function testDocumentationIsFoundByItsRelationType(): void
    {
        $this->assertSame('https://localhost/docs.jsonld', ApiDocumentation::linkedFrom(self::response(['<https://localhost/docs.jsonld>; rel="' . self::REL . '"', '<https://localhost:443/.well-known/mercure>; rel="mercure"'])));
        $this->assertSame('/docs.jsonld', ApiDocumentation::linkedFrom(self::response(['</docs.jsonld>; rel="' . self::REL . '", </.well-known/mercure>; rel="mercure"'])));
        $this->assertNull(ApiDocumentation::linkedFrom(self::response(['</.well-known/mercure>; rel="mercure"'])));
        $this->assertNull(ApiDocumentation::linkedFrom(self::response([])));
    }

    public function testDocumentationIsNotTheFirstLinkOfTheHeaderThatNamesIt(): void
    {
        $header = '<http://www.w3.org/ns/hydra/error>; rel="http://www.w3.org/ns/json-ld#error",<https://localhost/docs.jsonld>; rel="' . self::REL . '"';

        $this->assertSame('https://localhost/docs.jsonld', ApiDocumentation::linkedFrom(self::response([$header])));
    }

    /**
     * @param list<string> $headers
     */
    private static function response(array $headers): ResponseInterface
    {
        return new MockHttpClient(new MockResponse('{}', ['response_headers' => ['link' => $headers]]), 'https://localhost')->request('GET', '/books');
    }
}
