<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Mcp\AffordanceInvoker;
use ApiToMcp\Mcp\StoredAffordance;
use Mcp\Schema\Content\TextContent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AffordanceInvokerTest extends TestCase
{
    public function testAnUpstreamErrorIsAToolErrorCarryingTheStatusAndTheBody(): void
    {
        $invoker = new AffordanceInvoker(new MockHttpClient(new MockResponse('{"detail":"title: This value should not be blank."}', ['http_code' => 422]), 'https://localhost'));
        $tool = new StoredAffordance('create_book', '', ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]], 'operation', '/books', method: 'POST');

        $result = $invoker->invoke($tool, ['title' => '']);

        $this->assertTrue($result->isError);
        $this->assertInstanceOf(TextContent::class, $result->content[0]);
        $this->assertStringContainsString('HTTP 422', $result->content[0]->text);
        $this->assertStringContainsString('This value should not be blank.', $result->content[0]->text);
    }

    public function testAnUpstreamSuccessIsItsBody(): void
    {
        $invoker = new AffordanceInvoker(new MockHttpClient(new MockResponse('{"@id":"/books/1"}', ['http_code' => 201]), 'https://localhost'));
        $tool = new StoredAffordance('create_book', '', ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]], 'operation', '/books', method: 'POST');

        $result = $invoker->invoke($tool, ['title' => 'Hyperion']);

        $this->assertFalse($result->isError);
        $this->assertInstanceOf(TextContent::class, $result->content[0]);
        $this->assertSame('{"@id":"/books/1"}', $result->content[0]->text);
    }

    public function testBodyPropertiesNamedLikeTargetArgumentsAreSent(): void
    {
        $requests = [];
        $invoker = new AffordanceInvoker(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body']];

            return new MockResponse('{}');
        }, 'https://localhost'));
        $tool = new StoredAffordance('put_webhook', '', ['type' => 'object', 'properties' => ['resource_uri' => ['type' => 'string'], 'uri' => ['type' => 'string'], 'payload' => ['type' => 'string']]], 'operation', method: 'PUT', targetParam: 'resource_uri');

        $invoker->invoke($tool, ['resource_uri' => '/webhooks/1', 'uri' => 'https://hooks.example/x', 'payload' => 'full']);

        $this->assertSame([['PUT', 'https://localhost/webhooks/1', '{"uri":"https:\/\/hooks.example\/x","payload":"full"}']], $requests);
    }

    public function testAFreePayloadIsTheBody(): void
    {
        $requests = [];
        $invoker = new AffordanceInvoker(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body']];

            return new MockResponse('{}');
        }, 'https://localhost'));
        $tool = new StoredAffordance('put_thing', '', ['type' => 'object', 'properties' => ['uri' => ['type' => 'string'], 'payload' => ['type' => 'object']]], 'operation', method: 'PUT', targetParam: 'uri', payloadParam: 'payload');

        $invoker->invoke($tool, ['uri' => '/things/1', 'payload' => ['name' => 'x']]);

        $this->assertSame([['PUT', 'https://localhost/things/1', '{"name":"x"}']], $requests);
    }

    public function testASearchSendsAVariableNamedCollectionToTheGivenCollection(): void
    {
        $requests = [];
        $invoker = new AffordanceInvoker(new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = [$method, $url];

            return new MockResponse('{}');
        }, 'https://localhost'));
        $tool = new StoredAffordance('search_reviews', '', ['type' => 'object', 'properties' => ['collection_iri' => ['type' => 'string'], 'collection' => ['type' => 'string']]], 'search', paramNames: ['collection' => 'collection'], targetParam: 'collection_iri');

        $invoker->invoke($tool, ['collection_iri' => '/books/1/reviews', 'collection' => 'classics']);

        $this->assertSame([['GET', 'https://localhost/books/1/reviews?collection=classics']], $requests);
    }
}
