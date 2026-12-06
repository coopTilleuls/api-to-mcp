<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Mercure\ListenTopic;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ListenDelegationTest extends WebTestCase
{
    private const array ENVIRONMENT = [
        'MERCURE_URL' => 'http://php/.well-known/mercure',
        'MERCURE_JWT_ISSUER' => 'https://localhost',
        'MERCURE_SUBSCRIBER_JWT_KEY' => 'subscriber-key-subscriber-key-00',
        'MERCURE_PUBLISHER_JWT_KEY' => 'publisher-key-publisher-key-0000',
    ];

    protected function tearDown(): void
    {
        foreach ([...self::ENVIRONMENT, 'MCP_LISTEN_DELEGATION' => ''] as $name => $_) {
            unset($_SERVER[$name]);
        }
        parent::tearDown();
    }

    public function testListenIsDelegatedToTheHub(): void
    {
        $this->boot('1');

        $response = $this->listen(12);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type', ''));
        $this->assertNotInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('', $response->getContent());
        $this->assertSame(12, ListenTopic::fromString($response->headers->get('Mercure-Stream', ''))?->id);
        $this->assertNotSame('', $response->headers->get('Mercure-Stream-Token', ''));
    }

    public function testListenIsStreamedByPhpWhenDisabled(): void
    {
        $this->boot('0');

        $response = $this->listen(12);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type', ''));
        $this->assertFalse($response->headers->has('Mercure-Stream'));
        $this->assertFalse($response->headers->has('Mercure-Stream-Token'));
    }

    private function boot(string $flag): void
    {
        foreach ([...self::ENVIRONMENT, 'MCP_LISTEN_DELEGATION' => $flag] as $name => $value) {
            $_SERVER[$name] = $value;
        }
        static::bootKernel();
    }

    private function listen(int $id): Response
    {
        $method = 'subscriptions/listen';
        $params = ['notifications' => ['toolsListChanged' => true], '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
        ]];

        $request = Request::create('/mcp', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => $method,
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));

        // The kernel, not the browser: the browser would send the stream, and hold the test for its whole lifetime.
        return self::$kernel->handle($request);
    }
}
