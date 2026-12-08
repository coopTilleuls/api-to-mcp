<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiToMcp\Tests\Security\TokenMint;
use Jose\Component\Core\JWK;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Response;

final class ListenStreamTest extends WebTestCase
{
    private const string ISSUER = 'https://idp.example.com/realms/demo';
    private const string RESOURCE = 'https://gw.example.com/mcp';
    private const array OAUTH = ['GATEWAY_AUTH' => 'oauth', 'OAUTH_ISSUER' => self::ISSUER, 'OAUTH_RESOURCE' => self::RESOURCE, 'OAUTH_AUDIENCE' => 'mcp-gateway', 'UPSTREAM_AUTH' => 'none'];
    private const array EVERY_NOTIFICATION = ['toolsListChanged' => true, 'promptsListChanged' => true, 'resourcesListChanged' => true, 'resourceSubscriptions' => ['https://localhost/books/1']];
    private const float IMMEDIATE = 2.0;
    private const int HARD_TIMEOUT = 5;

    private KernelBrowser $browser;

    protected function tearDown(): void
    {
        foreach (self::OAUTH as $name => $value) {
            unset($_SERVER[$name]);
        }
        parent::tearDown();
    }

    public function testAListenStreamNothingCanBePublishedOnIsAcknowledgedThenCompletedAtOnce(): void
    {
        $this->browser = self::createClient();

        $started = microtime(true);
        $frames = $this->listen(7, self::EVERY_NOTIFICATION);
        $elapsed = microtime(true) - $started;

        $response = $this->browser->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type', ''));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control', ''));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $this->assertNull($response->headers->get('Mcp-Session-Id'));

        $this->assertSame([
            [
                'jsonrpc' => '2.0',
                'method' => 'notifications/subscriptions/acknowledged',
                'params' => ['_meta' => ['io.modelcontextprotocol/subscriptionId' => 7], 'notifications' => []],
            ],
            [
                'jsonrpc' => '2.0',
                'id' => 7,
                'result' => ['resultType' => 'complete', '_meta' => [
                    'io.modelcontextprotocol/subscriptionId' => 7,
                    'io.modelcontextprotocol/serverInfo' => ['name' => 'api_to_mcp', 'version' => '0.0.1'],
                ]],
            ],
        ], $frames);
        $this->assertLessThan(self::IMMEDIATE, $elapsed);
    }

    public function testAStringRequestIdIsTheSubscriptionId(): void
    {
        $this->browser = self::createClient();

        $frames = $this->listen('listen-1');

        $this->assertCount(2, $frames);
        $this->assertSame('listen-1', $frames[0]['params']['_meta']['io.modelcontextprotocol/subscriptionId']);
        $this->assertSame('listen-1', $frames[1]['id']);
    }

    public function testAToolListRightAfterAListenIsAnswered(): void
    {
        $this->browser = self::createClient();

        $this->listen(1);
        $tools = $this->rpc(2, 'tools/list');

        $this->assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());
        $this->assertContains('read_api_resource', array_column($tools[0]['result']['tools'] ?? [], 'name'));
    }

    public function testAListenRequestOfAnotherRevisionIsStillRefused(): void
    {
        $this->browser = self::createClient();

        $this->rpc(1, 'subscriptions/listen', ['notifications' => new \stdClass()], revision: '2030-01-01');

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->browser->getResponse()->getStatusCode());
    }

    public function testInOAuthModeAListenWithoutATokenIsChallengedAndWithOneCompletesAtOnce(): void
    {
        foreach (self::OAUTH as $name => $value) {
            $_SERVER[$name] = $value;
        }
        $key = TokenMint::rsaKey('key-1');

        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get('cache.app')->clear();
        self::getContainer()->set('api_to_mcp.identity_provider.client', new MockHttpClient(static fn (string $method, string $url): JsonMockResponse => match ($url) {
            self::ISSUER . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => self::ISSUER, 'jwks_uri' => self::ISSUER . '/certs']),
            self::ISSUER . '/certs' => new JsonMockResponse(['keys' => [$key->toPublic()->jsonSerialize()]]),
            default => new JsonMockResponse([], ['http_code' => 404]),
        }));

        $this->listen(1);
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->browser->getResponse()->getStatusCode());
        $this->assertStringStartsWith('Bearer ', $this->browser->getResponse()->headers->get('WWW-Authenticate', ''));

        $started = microtime(true);
        $frames = $this->listen(2, authorization: 'Bearer ' . $this->token($key));
        $elapsed = microtime(true) - $started;

        $this->assertSame(Response::HTTP_OK, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(['notifications/subscriptions/acknowledged', 2], [$frames[0]['method'] ?? null, $frames[1]['id'] ?? null]);
        $this->assertSame('complete', $frames[1]['result']['resultType'] ?? null);
        $this->assertLessThan(self::IMMEDIATE, $elapsed);
    }

    private function token(JWK $key): string
    {
        return TokenMint::rs256($key, ['iss' => self::ISSUER, 'sub' => 'alice', 'aud' => 'mcp-gateway', 'iat' => time() - 10, 'exp' => time() + 300]);
    }

    /**
     * @param array<string, mixed> $notifications
     *
     * @return list<array<string, mixed>>
     */
    private function listen(int|string $id, array $notifications = [], ?string $authorization = null): array
    {
        return $this->rpc($id, 'subscriptions/listen', ['notifications' => (object) $notifications], $authorization);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<array<string, mixed>> every JSON-RPC message of the answer, in order
     */
    private function rpc(int|string $id, string $method, array $params = [], ?string $authorization = null, string $revision = '2026-07-28'): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => $revision,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
        ];
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => $revision, 'HTTP_MCP_METHOD' => $method];
        if (null !== $authorization) {
            $headers['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->requestWithinHardTimeout($headers, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));

        $response = $this->browser->getResponse();
        $body = $this->browser->getInternalResponse()->getContent();

        if (!str_starts_with($response->headers->get('Content-Type', ''), 'text/event-stream')) {
            $decoded = json_decode($body, true);

            return \is_array($decoded) ? [$decoded] : [];
        }

        preg_match_all('/^data: (.+)$/m', $body, $events);

        return array_map(static fn (string $event): array => json_decode($event, true, flags: \JSON_THROW_ON_ERROR), $events[1]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function requestWithinHardTimeout(array $headers, string $body): void
    {
        pcntl_async_signals(true);
        pcntl_signal(\SIGALRM, static fn () => throw new \RuntimeException(\sprintf('The stream was still open after %d s.', self::HARD_TIMEOUT)));
        pcntl_alarm(self::HARD_TIMEOUT);

        try {
            $this->browser->request('POST', '/mcp', [], [], $headers, $body);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(\SIGALRM, \SIG_DFL);
        }
    }
}
