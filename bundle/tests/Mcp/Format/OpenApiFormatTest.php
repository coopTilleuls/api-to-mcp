<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\OpenApiFormat;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Security\KeyedHash;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\ResponseInterface;

class OpenApiFormatTest extends TestCase
{
    private const string DOCUMENT_URL = 'https://localhost/openapi.json';
    private const array SERVICE_DESC = ['link' => ['<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation", </openapi.json>; rel="service-desc"']];

    /** @var list<string> */
    private array $requested = [];

    public function testSupportsJsonWithAServiceDescription(): void
    {
        $format = $this->format();

        $this->assertTrue($format->supports($this->response('/api/books/42', ['id' => '42'], headers: self::SERVICE_DESC), (object) ['id' => '42']));
        $this->assertTrue($format->supports($this->response('/api/books/42', ['id' => '42'], 'application/problem+json', self::SERVICE_DESC), (object) ['id' => '42']));
        $this->assertFalse($format->supports($this->response('/api/books/42', ['id' => '42']), (object) ['id' => '42']), 'No Link and no configured document');
        $this->assertTrue($this->format(self::DOCUMENT_URL)->supports($this->response('/api/books/42', ['id' => '42']), (object) ['id' => '42']));
        $this->assertFalse($format->supports($this->response('/api/books/42', ['id' => '42'], 'text/plain', self::SERVICE_DESC), (object) ['id' => '42']));
    }

    public function testDocumentIsFetchedOnce(): void
    {
        $format = $this->format();
        $this->describe($format, '/api/books/42', ['id' => '42']);
        $this->describe($format, '/api/books/43', ['id' => '43']);

        $this->assertSame([self::DOCUMENT_URL], array_values(array_filter($this->requested, static fn (string $url): bool => self::DOCUMENT_URL === $url)));
    }

    public function testLiteralSegmentWinsOverParameter(): void
    {
        $described = $this->describe($this->format(), '/api/books/latest', ['id' => '1']);

        $this->assertSame(['GET'], self::methods($described));
        $this->assertSame('latestBook', $described->operations[0]->title);
    }

    public function testUnknownPathHasNoOperation(): void
    {
        $described = $this->describe($this->format(), '/api/shelves/1', ['id' => '1']);

        $this->assertSame([], $described->operations);
        $this->assertSame([], $described->actions);
    }

    public function testGetTakesTheQueryParametersAndPostTheRequestBody(): void
    {
        $operations = self::byMethod($this->describe($this->format(), '/api/books?page=2', ['items' => []]));

        $this->assertSame(
            '{"type":"object","properties":{"page":{"type":"integer"},"q":{"type":"string"}},"required":["page"]}',
            json_encode($operations['GET']->inputSchema),
        );
        $this->assertSame('listBooks', $operations['GET']->title);
        $this->assertSame('application/json', $operations['POST']->encodingType);
        $this->assertSame('Create a book', $operations['POST']->description);
        $this->assertArrayHasKey('title', (array) $operations['POST']->inputSchema['properties']);
    }

    public function testBodySchemaResolvesReferencesDropsReadOnlyAndCloses(): void
    {
        $operations = self::byMethod($this->describe($this->format(), '/api/books/42', ['id' => '42', 'authorId' => '7']));

        $this->assertSame(['GET', 'PATCH', 'DELETE'], array_keys($operations));
        $this->assertSame('application/merge-patch+json', $operations['PATCH']->encodingType);
        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string'],
                'author' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'books' => ['type' => 'array', 'items' => []]]],
            ],
            'additionalProperties' => false,
        ], json_decode(json_encode($operations['PATCH']->inputSchema), true));
        $this->assertSame('{"type":"object","properties":{}}', json_encode($operations['DELETE']->inputSchema));

        $validator = new SchemaValidator();
        $this->assertSame([], $validator->validateAgainstJsonSchema(['title' => 'Endymion'], $operations['PATCH']->inputSchema));
        $this->assertNotSame([], $validator->validateAgainstJsonSchema(['@id' => '/books/42'], $operations['PATCH']->inputSchema));
    }

    public function testChildPathsBecomeActionsAndDeclaredLinksWin(): void
    {
        $described = $this->describe($this->format(), '/api/books/42', ['id' => '42', 'authorId' => '7']);
        $actions = array_column(array_map(static fn (ResourceAction $action): array => [$action->name, $action], $described->actions), 1, 0);

        $this->assertEqualsCanonicalizing(['publish_book', 'archive', 'post_reviews'], array_keys($actions));
        $this->assertSame('/api/books/42/publication', $actions['publish_book']->target);
        $this->assertSame('POST', $actions['publish_book']->method);
        $this->assertSame('application/json', $actions['publish_book']->encodingType);
        $this->assertSame('Publish the book', $actions['publish_book']->description);
        $this->assertSame('/api/books/42/archive', $actions['archive']->target);
        $this->assertSame('Archive it', $actions['archive']->description);
    }

    public function testLinksFromChildPathsAndDeclaredLinks(): void
    {
        $described = $this->describe($this->format(), '/api/books/42', ['id' => '42', 'authorId' => '7']);

        $this->assertEqualsCanonicalizing([
            ['rel' => 'reviews', 'uri' => '/api/books/42/reviews'],
            ['rel' => 'author', 'uri' => '/api/authors/7'],
        ], self::links($described));
    }

    public function testCollectionMembersBecomeItemLinks(): void
    {
        $members = [['id' => '1', 'title' => 'Hyperion'], ['id' => 2, 'name' => 'Endymion'], ['isbn' => 'none']];

        $wrapped = $this->describe($this->format(), '/api/books', ['items' => $members, 'total' => 3]);
        $bare = $this->describe($this->format(), '/api/books', $members);

        $expected = [
            ['rel' => 'latest', 'uri' => '/api/books/latest'],
            ['rel' => 'item', 'uri' => '/api/books/1', 'title' => 'Hyperion'],
            ['rel' => 'item', 'uri' => '/api/books/2', 'title' => 'Endymion'],
        ];
        $this->assertSame($expected, self::links($wrapped));
        $this->assertSame($expected, self::links($bare));
        $this->assertSame($members, json_decode(json_encode($bare->resource), true));
    }

    public function testItemParameterEndingWithIdReadsTheIdProperty(): void
    {
        $described = $this->describe($this->format(), '/api/authors', ['data' => [['id' => 7, 'name' => 'Dan Simmons']]]);

        $this->assertSame([['rel' => 'item', 'uri' => '/api/authors/7', 'title' => 'Dan Simmons']], self::links($described));
    }

    public function testAbsoluteRequestKeepsItsOrigin(): void
    {
        $described = $this->describe($this->format(), 'https://localhost/api/books/42', ['id' => '42', 'authorId' => '7']);

        $this->assertContains(['rel' => 'author', 'uri' => 'https://localhost/api/authors/7'], self::links($described));
    }

    public function testEntryPointIsSynthesizedFromTheConfiguredDocument(): void
    {
        $format = $this->format(self::DOCUMENT_URL);
        $response = $this->response('/', '<html></html>', 'text/html', status: 404);

        $this->assertTrue($format->supports($response, null));
        $described = $format->describe('/', $response, null);

        $this->assertSame(['title' => 'Library', 'description' => 'Books and authors'], (array) $described->resource);
        $this->assertSame([], $described->operations);
        $this->assertSame([
            ['rel' => 'books', 'uri' => '/api/books'],
            ['rel' => 'books/latest', 'uri' => '/api/books/latest'],
            ['rel' => 'authors', 'uri' => '/api/authors'],
        ], self::links($described));
    }

    public function testEntryPointNeedsTheConfiguredDocument(): void
    {
        $this->assertFalse($this->format()->supports($this->response('/', '', 'text/html', self::SERVICE_DESC, 404), null));
        $this->assertFalse($this->format(self::DOCUMENT_URL)->supports($this->response('/api/shelves', '', 'text/html', status: 404), null));
        $this->assertFalse($this->format(self::DOCUMENT_URL)->supports($this->response('/', '', 'application/json', status: 500), null));
    }

    private function format(string $configuredUrl = ''): OpenApiFormat
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requested[] = $url;

            return new MockResponse(json_encode(self::document()), ['response_headers' => ['content-type' => 'application/json']]);
        }, 'https://localhost');

        return new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')), $configuredUrl));
    }

    /**
     * @param array<mixed>|string  $body
     * @param array<string, mixed> $headers
     */
    private function response(string $uri, array|string $body, string $contentType = 'application/json', array $headers = [], int $status = 200): ResponseInterface
    {
        $content = \is_string($body) ? $body : json_encode($body);

        return new MockHttpClient(new MockResponse($content, ['http_code' => $status, 'response_headers' => ['content-type' => $contentType] + $headers]), 'https://localhost')->request('GET', $uri);
    }

    /**
     * @param array<mixed> $body
     */
    private function describe(OpenApiFormat $format, string $uri, array $body): DescribedResource
    {
        $response = $this->response($uri, $body, headers: self::SERVICE_DESC);
        $decoded = json_decode(json_encode($body));
        $this->assertTrue($format->supports($response, $decoded));

        return $format->describe($uri, $response, $decoded);
    }

    /**
     * @return list<string>
     */
    private static function methods(DescribedResource $described): array
    {
        return array_map(static fn (OperationDescription $operation): string => $operation->method, $described->operations);
    }

    /**
     * @return array<string, OperationDescription>
     */
    private static function byMethod(DescribedResource $described): array
    {
        return array_combine(self::methods($described), $described->operations);
    }

    /**
     * @return list<array<string, string>>
     */
    private static function links(DescribedResource $described): array
    {
        return array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links);
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(): array
    {
        $id = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']];

        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Library', 'version' => '1', 'description' => 'Books and authors'],
            'servers' => [['url' => 'https://localhost/api']],
            'paths' => [
                '/books' => [
                    'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]],
                    'get' => [
                        'operationId' => 'listBooks',
                        'parameters' => [['$ref' => '#/components/parameters/page'], ['name' => 'X-Trace', 'in' => 'header', 'schema' => ['type' => 'string']]],
                    ],
                    'post' => ['operationId' => 'createBook', 'summary' => 'Create a book', 'requestBody' => ['$ref' => '#/components/requestBodies/BookBody']],
                ],
                '/books/{id}' => [
                    'parameters' => [$id],
                    'get' => [
                        'operationId' => 'getBook',
                        'responses' => [
                            '200' => [
                                'description' => 'A book',
                                'links' => [
                                    'author' => ['operationId' => 'getAuthor', 'parameters' => ['authorId' => '$response.body#/authorId']],
                                    'archive' => ['operationRef' => '#/paths/~1books~1{id}~1archive/post', 'parameters' => ['path.id' => '$request.path.id'], 'description' => 'Archive it'],
                                    'broken' => ['operationId' => 'getAuthor', 'parameters' => ['authorId' => 'seven']],
                                    'missing' => ['operationId' => 'getAuthor', 'parameters' => ['authorId' => '$response.body#/nope']],
                                ],
                            ],
                        ],
                    ],
                    'patch' => ['operationId' => 'patchBook', 'requestBody' => ['content' => ['application/merge-patch+json' => ['schema' => ['$ref' => '#/components/schemas/Book']]]]],
                    'delete' => ['operationId' => 'deleteBook'],
                ],
                '/books/latest' => ['get' => ['operationId' => 'latestBook']],
                '/books/{id}/publication' => [
                    'parameters' => [$id],
                    'post' => [
                        'operationId' => 'publishBook',
                        'summary' => 'Publish the book',
                        'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['at' => ['type' => 'string']]]]]],
                    ],
                ],
                '/books/{id}/archive' => ['parameters' => [$id], 'post' => ['operationId' => 'archiveBook']],
                '/books/{id}/reviews' => ['parameters' => [$id], 'get' => ['operationId' => 'listReviews'], 'post' => ['summary' => 'Review it']],
                '/authors' => ['get' => ['operationId' => 'listAuthors']],
                '/authors/{authorId}' => ['parameters' => [['name' => 'authorId', 'in' => 'path', 'required' => true]], 'get' => ['operationId' => 'getAuthor']],
            ],
            'components' => [
                'parameters' => ['page' => ['name' => 'page', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer']]],
                'requestBodies' => [
                    'BookBody' => ['content' => [
                        'application/ld+json' => ['schema' => ['type' => 'object']],
                        'application/json' => ['schema' => ['$ref' => '#/components/schemas/Book']],
                    ]],
                ],
                'schemas' => [
                    'Book' => ['type' => 'object', 'properties' => [
                        'id' => ['type' => 'string', 'readOnly' => true],
                        'title' => ['type' => 'string'],
                        'author' => ['$ref' => '#/components/schemas/Author'],
                    ]],
                    'Author' => ['type' => 'object', 'properties' => [
                        'name' => ['type' => 'string'],
                        'books' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Book']],
                    ]],
                ],
            ],
        ];
    }
}
