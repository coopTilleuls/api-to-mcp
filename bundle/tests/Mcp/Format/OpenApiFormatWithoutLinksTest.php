<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\OpenApiFormat;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Security\KeyedHash;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * An OpenAPI 3.0 document captured from a third-party API: base path in `servers`, no links, no service-desc header.
 */
class OpenApiFormatWithoutLinksTest extends TestCase
{
    private const string FIXTURES = 'OpenApiWithoutLinks/';
    private const string DOCUMENT_URL = 'https://localhost/api/v3/openapi.json';

    public function testPathWithoutGetIsDescribedFromTheDocument(): void
    {
        $described = $this->describe('/api/v3/pet', new MockResponse('', ['http_code' => 405]));

        $this->assertNull($described->resource);
        $this->assertSame(['status' => 405, 'body' => ''], $described->upstream);
        $this->assertSame(['PUT', 'POST'], array_keys(self::byMethod($described)));
        $this->assertEqualsCanonicalizing([
            ['rel' => 'findByStatus', 'uri' => '/api/v3/pet/findByStatus'],
            ['rel' => 'findByTags', 'uri' => '/api/v3/pet/findByTags'],
        ], array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links));
    }

    public function testReadRefusedByTheApiIsDescribedWithTheUpstreamStatus(): void
    {
        $described = $this->describe('/api/v3/pet/findByStatus?status=bogus', CapturedResponse::mock(self::FIXTURES . 'filtered-list-bad-query'));

        $this->assertNull($described->resource);
        $this->assertSame(400, $described->upstream['status']);
        $this->assertStringContainsString('is not in the allowable values', $described->upstream['body']);
        $this->assertSame(['GET'], array_keys(self::byMethod($described)));

        $array = $described->toArray();
        $this->assertNull($array['resource']);
        $this->assertSame(400, $array['upstream']['status']);
    }

    public function testErrorOnAPathTheDocumentDoesNotKnowIsNotDescribed(): void
    {
        $format = $this->format();

        $this->assertFalse($format->supports(self::response('/api/v3/kennel', new MockResponse('{"code":404}', ['http_code' => 404, 'response_headers' => ['content-type' => 'application/json']])), null));
        $this->assertFalse($format->supports(self::response('/api/v3/pet', new MockResponse('', ['http_code' => 500])), null));
    }

    public function testInputSchemasCarryQueryParametersAndTheJsonRequestBody(): void
    {
        $collection = self::byMethod($this->describe('/api/v3/pet', new MockResponse('', ['http_code' => 405])));
        $member = self::byMethod($this->describe('/api/v3/pet/1', CapturedResponse::mock(self::FIXTURES . 'member')));
        $filtered = self::byMethod($this->describe('/api/v3/pet/findByStatus?status=sold', CapturedResponse::mock(self::FIXTURES . 'filtered-list')));

        $create = json_decode(json_encode($collection['POST']->inputSchema), true);
        $this->assertSame(['name', 'photoUrls'], $create['required']);
        $this->assertSame(['id', 'name', 'category', 'photoUrls', 'tags', 'status'], array_keys($create['properties']));
        $this->assertSame(['id', 'name'], array_keys($create['properties']['category']['properties']));
        $this->assertFalse($create['additionalProperties']);
        $this->assertSame('application/json', $collection['POST']->encodingType);
        $this->assertSame([], $collection['POST']->queryParameters);
        $this->assertSame($create['properties'], json_decode(json_encode($collection['PUT']->inputSchema), true)['properties']);

        $validator = new SchemaValidator();
        $this->assertSame([], $validator->validateAgainstJsonSchema(CapturedResponse::requestPayload(self::FIXTURES . 'created-member'), $collection['POST']->inputSchema));
        $this->assertNotSame([], $validator->validateAgainstJsonSchema(['id' => 1], $collection['POST']->inputSchema), 'name and photoUrls are required');

        $this->assertSame(
            '{"type":"object","properties":{"name":{"type":"string"},"status":{"type":"string"}},"additionalProperties":false}',
            json_encode($member['POST']->inputSchema),
        );
        $this->assertSame(['name', 'status'], $member['POST']->queryParameters);
        $this->assertSame('{"type":"object","properties":{}}', json_encode($member['GET']->inputSchema), 'A path parameter is already in the URI');
        $this->assertSame('{"type":"object","properties":{}}', json_encode($member['DELETE']->inputSchema), 'A header parameter is not a payload member');

        $this->assertSame(
            '{"type":"object","properties":{"status":{"type":"string","default":"available","enum":["available","pending","sold"]}}}',
            json_encode($filtered['GET']->inputSchema),
        );
        $this->assertSame([], $filtered['GET']->queryParameters);
    }

    public function testEntryPointListsEveryPathWithoutTemplateParameter(): void
    {
        $described = $this->describe('/', CapturedResponse::mock(self::FIXTURES . 'html-root'));

        $this->assertSame('Swagger Petstore - OpenAPI 3.0', $described->resource->title);
        $this->assertSame([
            ['rel' => 'pet', 'uri' => '/api/v3/pet'],
            ['rel' => 'pet/findByStatus', 'uri' => '/api/v3/pet/findByStatus'],
            ['rel' => 'pet/findByTags', 'uri' => '/api/v3/pet/findByTags'],
            ['rel' => 'store/inventory', 'uri' => '/api/v3/store/inventory'],
            ['rel' => 'store/order', 'uri' => '/api/v3/store/order'],
            ['rel' => 'user', 'uri' => '/api/v3/user'],
            ['rel' => 'user/createWithList', 'uri' => '/api/v3/user/createWithList'],
            ['rel' => 'user/login', 'uri' => '/api/v3/user/login'],
            ['rel' => 'user/logout', 'uri' => '/api/v3/user/logout'],
        ], array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links));
    }

    public function testPlainTextLabelledAsJsonIsReadAsText(): void
    {
        $read = $this->describe('/api/v3/user/login?username=user1', CapturedResponse::mock(self::FIXTURES . 'read-plain-text-as-json'));

        $this->assertStringStartsWith('Logged in user session: ', $read->resource);
        $this->assertNull($read->upstream);
        $this->assertSame(['GET'], array_keys(self::byMethod($read)));
    }

    public function testMissingMemberOfAReadablePathIsNotDescribed(): void
    {
        $response = self::response('/api/v3/pet/999999', CapturedResponse::mock(self::FIXTURES . 'missing-member-plain-text-as-json'));

        $this->assertFalse($this->format()->supports($response, null));
    }

    public function testRequestBodyAndQueryParametersShareOnePayload(): void
    {
        $document = [
            'openapi' => '3.0.2',
            'paths' => ['/notes/{id}' => ['put' => [
                'parameters' => [
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ['name' => 'notify', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'boolean']],
                    ['name' => 'text', 'in' => 'query', 'schema' => ['type' => 'integer']],
                ],
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['text'], 'properties' => ['text' => ['type' => 'string']]]]]],
            ]]],
        ];

        $put = self::byMethod($this->describe('/notes/1', new MockResponse('', ['http_code' => 405]), json_encode($document)))['PUT'];

        $this->assertSame(
            '{"type":"object","required":["text","notify"],"properties":{"text":{"type":"string"},"notify":{"type":"boolean"}},"additionalProperties":false}',
            json_encode($put->inputSchema),
        );
        $this->assertSame(['notify'], $put->queryParameters);
    }

    private function format(?string $document = null): OpenApiFormat
    {
        $client = new MockHttpClient(static fn (): MockResponse => null === $document ? CapturedResponse::mock(self::FIXTURES . 'document') : new MockResponse($document), 'https://localhost');

        return new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')), self::DOCUMENT_URL));
    }

    private static function response(string $uri, MockResponse $response): ResponseInterface
    {
        return new MockHttpClient($response, 'https://localhost')->request('GET', $uri);
    }

    private function describe(string $uri, MockResponse $captured, ?string $document = null): DescribedResource
    {
        $format = $this->format($document);
        $response = self::response($uri, $captured);
        $decoded = $response->getStatusCode() < 300 ? json_decode($response->getContent(false)) : null;
        $body = $decoded instanceof \stdClass || \is_array($decoded) ? $decoded : null;
        $this->assertTrue($format->supports($response, $body), "{$uri} is not supported");

        return $format->describe($uri, $response, $body);
    }

    /**
     * @return array<string, OperationDescription>
     */
    private static function byMethod(DescribedResource $described): array
    {
        return array_column(array_map(static fn (OperationDescription $operation): array => [$operation->method, $operation], $described->operations), 1, 0);
    }
}
