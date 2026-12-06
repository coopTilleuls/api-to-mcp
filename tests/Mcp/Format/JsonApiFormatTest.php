<?php

declare(strict_types=1);

namespace App\Tests\Mcp\Format;

use App\Http\UpstreamCredentials;
use App\Mcp\DescribedResource;
use App\Mcp\Format\JsonApiFormat;
use App\Mcp\Format\OpenApi\OpenApiDocuments;
use App\Mcp\Format\OpenApiFormat;
use App\Mcp\OperationDescription;
use App\Mcp\ResourceLink;
use App\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The fixtures are not captures: no JSON:API server was at hand, they are written from the examples of
 * https://jsonapi.org/format/1.1/ ("Compound Documents", "Links", "Pagination", "Error Objects").
 */
class JsonApiFormatTest extends TestCase
{
    private const string FIXTURES = 'JsonApiSpecExamples/';
    private const array HOST = ['http://example.com' => 'https://localhost'];
    private const array SERVICE_DESC = ['Link: </openapi.json>; rel="service-desc"'];

    public function testSupportsTheJsonApiMediaType(): void
    {
        $format = $this->format();
        $typed = static fn (string $contentType, string $body = '{"data":null}', int $status = 200): ResponseInterface => self::response('/articles/1', new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type' => $contentType]]));

        $this->assertTrue($format->supports($typed('application/vnd.api+json'), (object) ['data' => null]));
        $this->assertTrue($format->supports($typed('application/vnd.api+json; profile="https://example.com/profiles/cursor"'), (object) ['data' => null]));
        $this->assertTrue($format->supports($typed('application/vnd.api+json', '{"errors":[]}', 404), null));
        $this->assertFalse($format->supports($typed('application/json'), (object) ['data' => null]));
        $this->assertFalse($format->supports($typed('application/vnd.api+json', '[]'), []), 'The top level of a JSON:API document is an object');
    }

    public function testCollectionLinksItsPagesAndTheMembersThatHaveASelfLink(): void
    {
        $described = $this->describe('/articles', 'articles');

        $this->assertSame('/articles', $described->uri);
        $this->assertSame([
            ['rel' => 'self', 'uri' => 'https://localhost/articles?page[number]=1'],
            ['rel' => 'first', 'uri' => 'https://localhost/articles?page[number]=1'],
            ['rel' => 'next', 'uri' => 'https://localhost/articles?page[number]=2'],
            ['rel' => 'last', 'uri' => 'https://localhost/articles?page[number]=13', 'title' => 'Last page'],
            ['rel' => 'describedby', 'uri' => 'https://localhost/schemas/articles'],
            ['rel' => 'item', 'uri' => 'https://localhost/articles/1'],
        ], self::links($described), 'Article 2 has no self link: JSON:API derives no URL from type and id');
        $this->assertCount(2, $described->resource->data);
    }

    public function testResourceLinksItsRelationships(): void
    {
        $described = $this->describe('/articles/1', 'article');

        $this->assertSame([
            ['rel' => 'self', 'uri' => 'https://localhost/articles/1/relationships/author', 'title' => 'author relationship'],
            ['rel' => 'related', 'uri' => 'https://localhost/articles/1/author', 'title' => 'author'],
            ['rel' => 'self', 'uri' => 'https://localhost/articles/1/relationships/comments', 'title' => 'comments relationship'],
            ['rel' => 'related', 'uri' => 'https://localhost/articles/1/comments', 'title' => 'Comments'],
        ], self::links($described), 'The self links are the URI that was read');
    }

    public function testSelfLinkOfAResourceReadThroughAnotherUriIsListed(): void
    {
        $described = $this->describe('/articles/1/author', 'article');

        $this->assertContains(['rel' => 'self', 'uri' => 'https://localhost/articles/1'], self::links($described));
    }

    public function testRelativeLinkIsKeptAsWritten(): void
    {
        $body = '{"links":{"related":"/articles/1/author"},"data":{"type":"people","id":"9"}}';
        $response = self::response('/articles/1/relationships/author', new MockResponse($body, ['response_headers' => ['content-type' => 'application/vnd.api+json']]));

        $this->assertSame(
            [['rel' => 'related', 'uri' => '/articles/1/author']],
            self::links($this->format()->describe('/articles/1/relationships/author', $response, json_decode($body))),
        );
    }

    public function testWithoutADescriptionOnlyTheReadIsOffered(): void
    {
        foreach (['/articles' => 'articles', '/articles/1' => 'article'] as $uri => $fixture) {
            $described = $this->describe($uri, $fixture);

            $this->assertSame(['GET'], array_keys(self::byMethod($described)));
            $this->assertSame([], $described->memberOperations);
            $this->assertSame([], $described->actions);
        }
    }

    public function testOperationsComeFromTheOpenApiDescription(): void
    {
        $collection = $this->describe('/articles', 'articles', self::SERVICE_DESC);
        $member = $this->describe('/articles/1', 'article', self::SERVICE_DESC);

        $this->assertSame(['GET', 'POST'], array_keys(self::byMethod($collection)));
        $this->assertSame(['GET', 'PATCH', 'DELETE'], array_keys(self::byMethod($member)));

        $create = self::byMethod($collection)['POST'];
        $this->assertSame('application/vnd.api+json', $create->encodingType);
        $this->assertSame(['data'], array_keys((array) $create->inputSchema['properties']));
        $this->assertSame('application/vnd.api+json', self::byMethod($member)['PATCH']->encodingType);

        $this->assertNotContains('https://localhost/articles/2', array_column(self::links($collection), 'uri'));
        $this->assertNotContains('/articles/2', array_column(self::links($collection), 'uri'), 'A member link is never built from an id');
        $this->assertContains(['rel' => 'item', 'uri' => 'https://localhost/articles/1'], self::links($collection));
        $this->assertContains(['rel' => 'publication', 'uri' => '/articles/1/publication'], self::links($member), 'Sub-paths of the description are linked');
    }

    public function testWriteBodyIsTheJsonApiOneWhenTheOperationDeclaresSeveralMediaTypes(): void
    {
        $document = file_get_contents(__DIR__.'/../../Fixtures/JsonApiWriteBodies/openapi.json');
        $collection = $this->describe('/articles', 'articles', self::SERVICE_DESC, $document);
        $member = $this->describe('/articles/1', 'article', self::SERVICE_DESC, $document);

        $create = self::byMethod($collection)['POST'];
        $this->assertSame('application/vnd.api+json', $create->encodingType);
        $this->assertSame(['data'], array_keys((array) $create->inputSchema['properties']));

        $update = self::byMethod($member)['PATCH'];
        $this->assertSame('application/vnd.api+json', $update->encodingType);
        $this->assertSame(['data'], array_keys((array) $update->inputSchema['properties']));
    }

    public function testErrorDocumentIsReadable(): void
    {
        $response = self::response('/articles/404', CapturedResponse::mock(self::FIXTURES.'missing-article'));
        $format = $this->format();

        $this->assertTrue($format->supports($response, null));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404 from the API: Not Found: No article has the id 404.');

        $format->describe('/articles/404', $response, null);
    }

    public function testReadRefusedOnADescribedPathKeepsItsOperations(): void
    {
        $refused = new MockResponse('{"errors":[{"status":"403","title":"Forbidden"}]}', ['http_code' => 403, 'response_headers' => ['content-type' => 'application/vnd.api+json', 'link' => ['</openapi.json>; rel="service-desc"']]]);
        $response = self::response('/articles', $refused);
        $described = $this->format()->describe('/articles', $response, null);

        $this->assertNull($described->resource);
        $this->assertSame(403, $described->upstream['status'] ?? null);
        $this->assertSame(['GET', 'POST'], array_keys(self::byMethod($described)));
    }

    private function format(?string $document = null): JsonApiFormat
    {
        $resource = ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => [
            'type' => 'object',
            'required' => ['type'],
            'properties' => [
                'type' => ['type' => 'string', 'enum' => ['articles']],
                'id' => ['type' => 'string'],
                'attributes' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]],
            ],
        ]]];
        $body = ['content' => ['application/vnd.api+json' => ['schema' => $resource]]];
        $document ??= json_encode([
            'openapi' => '3.1.0',
            'paths' => [
                '/articles' => ['get' => ['operationId' => 'listArticles'], 'post' => ['operationId' => 'createArticle', 'requestBody' => $body]],
                '/articles/{id}' => ['get' => ['operationId' => 'getArticle'], 'patch' => ['operationId' => 'updateArticle', 'requestBody' => $body], 'delete' => ['operationId' => 'deleteArticle']],
                '/articles/{id}/publication' => ['get' => ['operationId' => 'getPublication']],
            ],
        ]);
        $client = new MockHttpClient(static fn (string $method, string $url): MockResponse => 'https://localhost/openapi.json' === $url ? new MockResponse($document) : new MockResponse('', ['http_code' => 404]), 'https://localhost');

        return new JsonApiFormat(new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack()))));
    }

    private static function response(string $uri, MockResponse $response): ResponseInterface
    {
        return new MockHttpClient($response, 'https://localhost')->request('GET', $uri);
    }

    /**
     * @param list<string> $headers  added to the fixture's own
     * @param string|null  $document the OpenAPI document served, instead of the default one
     */
    private function describe(string $uri, string $fixture, array $headers = [], ?string $document = null): DescribedResource
    {
        $captured = CapturedResponse::mock(self::FIXTURES.$fixture, self::HOST);
        $mock = new MockResponse(CapturedResponse::body(self::FIXTURES.$fixture, self::HOST), ['response_headers' => ['Content-Type: application/vnd.api+json', ...$headers]]);
        $response = self::response($uri, [] === $headers ? $captured : $mock);
        $body = json_decode($response->getContent());
        $format = $this->format($document);
        $this->assertTrue($format->supports($response, $body));

        return $format->describe($uri, $response, $body);
    }

    /**
     * @return list<array{rel: string, uri: string, title?: string}>
     */
    private static function links(DescribedResource $described): array
    {
        return array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links);
    }

    /**
     * @return array<string, OperationDescription>
     */
    private static function byMethod(DescribedResource $described): array
    {
        return array_column(array_map(static fn (OperationDescription $operation): array => [$operation->method, $operation], $described->operations), 1, 0);
    }
}
