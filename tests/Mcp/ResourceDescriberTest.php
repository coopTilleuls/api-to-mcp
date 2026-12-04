<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Mcp\Format\HalFormsFormat;
use App\Mcp\ResourceDescriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ResourceDescriberTest extends TestCase
{
    public function testUnsupportedJsonIsReturnedWithoutOperations(): void
    {
        $described = $this->describer(new MockResponse('{"id":1}', ['response_headers' => ['content-type' => 'application/json']]))->describe('/books/1');

        $this->assertSame('/books/1', $described->uri);
        $this->assertSame(['id' => 1], (array) $described->resource);
        $this->assertSame([], $described->operations);
    }

    public function testFirstSupportingFormatDescribes(): void
    {
        $described = $this->describer(new MockResponse('{"_links":{"self":{"href":"/books/1"}}}', ['response_headers' => ['content-type' => 'application/hal+json']]))->describe('/books/1?x=1');

        $this->assertSame('/books/1', $described->uri);
        $this->assertSame(['GET'], array_column(array_map(static fn ($operation): array => $operation->toArray(), $described->operations), 'method'));
    }

    public function testHttpErrorNobodyDescribesKeepsTheClientError(): void
    {
        $this->expectException(ClientException::class);
        $this->expectExceptionMessage('HTTP 404 returned for "https://localhost/books/9"');

        $this->describer(new MockResponse('{"title":"Not Found"}', ['http_code' => 404, 'response_headers' => ['content-type' => 'application/hal+json']]))->describe('/books/9');
    }

    public function testInvalidJsonKeepsTheDecodingError(): void
    {
        $this->expectException(\JsonException::class);

        $this->describer(new MockResponse('<html></html>', ['response_headers' => ['content-type' => 'text/html']]))->describe('/');
    }

    private function describer(MockResponse $response): ResourceDescriber
    {
        return new ResourceDescriber(new MockHttpClient($response, 'https://localhost'), [new HalFormsFormat()]);
    }
}
