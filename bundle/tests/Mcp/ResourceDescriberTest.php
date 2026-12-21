<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\Format\JsonApiFormat;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\OpenApiFormat;
use ApiToMcp\Mcp\Format\ResourceFormat;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceDescriber;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Security\KeyedHash;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\ClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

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

    public function testLinkHeaderOfAnUndescribedJsonListPaginatesIt(): void
    {
        $described = $this->describer(CapturedResponse::mock('LinkHeaderNavigation/json-list'), [])->describe('/orders');

        $this->assertSame([
            ['rel' => 'next', 'uri' => '/orders?page=2'],
            ['rel' => 'last', 'uri' => '/orders?page=5'],
            ['rel' => 'help', 'uri' => '/help/orders', 'title' => 'About orders'],
        ], self::links($described), 'service-desc is what the gateway reads the operations from');
        $this->assertCount(2, $described->resource);
    }

    public function testLinkHeaderComesNextToTheLinksOfAnOpenApiDescription(): void
    {
        $document = json_encode(['openapi' => '3.1.0', 'paths' => ['/orders' => ['get' => ['operationId' => 'listOrders']], '/orders/{id}' => ['get' => ['operationId' => 'getOrder']]]]);
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested, $document): MockResponse {
            $requested[] = $url;

            return 'https://localhost/openapi.json' === $url ? new MockResponse($document) : CapturedResponse::mock('LinkHeaderNavigation/json-list');
        }, 'https://localhost');
        $format = new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret'))));

        $described = new ResourceDescriber($client, [$format])->describe('/orders');

        $this->assertSame(['GET'], array_map(static fn (OperationDescription $operation): string => $operation->method, $described->operations));
        $this->assertSame([
            ['rel' => 'item', 'uri' => '/orders/1'],
            ['rel' => 'item', 'uri' => '/orders/2'],
            ['rel' => 'next', 'uri' => '/orders?page=2'],
            ['rel' => 'last', 'uri' => '/orders?page=5'],
            ['rel' => 'help', 'uri' => '/help/orders', 'title' => 'About orders'],
        ], self::links($described));
        $this->assertSame(['https://localhost/orders', 'https://localhost/openapi.json'], $requested);
    }

    public function testLinkHeaderIsMergedWithHalLinksWithoutRequestingItsTargets(): void
    {
        $requested = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = "{$method} {$url}";

            return 'GET' === $method ? CapturedResponse::mock('LinkHeaderNavigation/hal-orders') : new MockResponse('', ['http_code' => 405]);
        }, 'https://localhost');

        $described = new ResourceDescriber($client, [new HalFormsFormat($client)])->describe('/orders');

        $this->assertSame([
            ['rel' => 'next', 'uri' => '/orders?page=2', 'title' => 'Next page'],
            ['rel' => 'last', 'uri' => '/orders?page=5', 'title' => 'Last page'],
            ['rel' => 'https://example.com/rels/status', 'uri' => 'https://status.example.com/orders'],
        ], self::links($described), 'One link per relation type and target, the title of the body wins; hints, mercure and links anchored elsewhere are left out');
        $this->assertSame(['GET https://localhost/orders', 'OPTIONS https://localhost/orders', 'OPTIONS https://localhost/orders?page=2', 'OPTIONS https://localhost/orders?page=5'], $requested, 'Only the links of the body are probed');
    }

    public function testLinkHeaderIsMergedWithJsonApiLinks(): void
    {
        $client = new MockHttpClient(static fn (): MockResponse => CapturedResponse::mock('JsonApiSpecExamples/articles', ['http://example.com' => 'https://localhost']), 'https://localhost');
        $format = new JsonApiFormat(new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')))));

        $links = self::links(new ResourceDescriber($client, [$format])->describe('/articles'));

        $this->assertCount(1, array_filter($links, static fn (array $link): bool => 'next' === $link['rel']));
        $this->assertContains(['rel' => 'next', 'uri' => 'https://localhost/articles?page[number]=2'], $links);
        $this->assertSame(['rel' => 'help', 'uri' => '/help'], end($links));
    }

    public function testSelfLinkOfTheHeaderIsTheResourceThatWasRead(): void
    {
        $response = new MockResponse('{"id":1}', ['response_headers' => ['content-type' => 'application/json', 'link' => ['<https://localhost/books/1>; rel="self canonical", </books/1>; rel="self"']]]);

        $this->assertSame([['rel' => 'canonical', 'uri' => 'https://localhost/books/1']], self::links($this->describer($response, [])->describe('/books/1')));
    }

    /**
     * @param list<ResourceFormat>|null $formats
     */
    private function describer(MockResponse $response, ?array $formats = null): ResourceDescriber
    {
        return new ResourceDescriber(new MockHttpClient($response, 'https://localhost'), $formats ?? [new HalFormsFormat()]);
    }

    /**
     * @return list<array{rel: string, uri: string, title?: string}>
     */
    private static function links(DescribedResource $described): array
    {
        return array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links);
    }
}
