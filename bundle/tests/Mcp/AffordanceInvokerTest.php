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
}
