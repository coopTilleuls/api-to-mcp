<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\TokenIntrospectionClient;
use ApiToMcp\Security\TokenIntrospectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TokenIntrospectionClientTest extends TestCase
{
    private const string ENDPOINT = 'https://idp.example.com/realms/demo/protocol/openid-connect/token/introspect';
    private const string TOKEN = 'introspected.token.value';
    private const string SECRET = 's3cr3t/value with+specials';

    /** @var list<array{method: string, url: string, headers: list<string>, body: string, options: array<string, mixed>}> */
    private array $requests = [];

    public function testTheRequestIsARfc7662IntrospectionAuthenticatedWithHttpBasic(): void
    {
        $this->assertTrue($this->client(new JsonMockResponse(['active' => true, 'sub' => 'alice']))->isActive(self::TOKEN));

        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame(self::ENDPOINT, $this->requests[0]['url']);
        $this->assertSame(0, $this->requests[0]['options']['max_redirects']);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $this->requests[0]['headers']);
        $this->assertContains('Accept: application/json', $this->requests[0]['headers']);
        $this->assertContains('Authorization: Basic ' . base64_encode('mcp-gateway:' . urlencode(self::SECRET)), $this->requests[0]['headers']);

        parse_str($this->requests[0]['body'], $form);
        $this->assertSame(['token' => self::TOKEN, 'token_type_hint' => 'access_token'], $form);
        $this->assertStringNotContainsString('client_secret', $this->requests[0]['body']);
    }

    public function testAnotherTokenTypeMayBeHinted(): void
    {
        $this->client(new JsonMockResponse(['active' => true]))->isActive(self::TOKEN, 'refresh_token');

        parse_str($this->requests[0]['body'], $form);
        $this->assertSame('refresh_token', $form['token_type_hint']);
    }

    public function testAnInactiveTokenIsToldApart(): void
    {
        $this->assertFalse($this->client(new JsonMockResponse(['active' => false]))->isActive(self::TOKEN));
        $this->assertCount(1, $this->requests);
    }

    public function testTheEndpointMayBeResolvedOnTheFirstIntrospection(): void
    {
        $resolved = 0;
        $client = new TokenIntrospectionClient($this->http(new JsonMockResponse(['active' => true])), static function () use (&$resolved): string {
            ++$resolved;

            return self::ENDPOINT;
        }, 'mcp-gateway', self::SECRET);
        $this->assertSame(0, $resolved);

        $client->isActive(self::TOKEN);

        // @phpstan-ignore method.impossibleType (PHPStan does not see the writes of the closure that captured the variable by reference)
        $this->assertSame(1, $resolved);
        $this->assertSame(self::ENDPOINT, $this->requests[0]['url']);
    }

    #[DataProvider('unusableAnswers')]
    public function testAnAnswerThatDoesNotSayWhetherTheTokenIsActiveSettlesNothing(MockResponse $response, string $inMessage): void
    {
        try {
            $this->client($response)->isActive(self::TOKEN);
            $this->fail('The introspection must fail.');
        } catch (TokenIntrospectionException $e) {
            $this->assertStringContainsString($inMessage, $e->getMessage());
            $this->assertStringNotContainsString('leaked', $e->getMessage());
            $this->assertNoSecretIn($e);
        }
    }

    /**
     * @return iterable<string, array{MockResponse, string}>
     */
    public static function unusableAnswers(): iterable
    {
        $echo = 'leaked ' . self::SECRET . ' ' . self::TOKEN;

        yield 'no "active"' => [new JsonMockResponse(['sub' => 'leaked', 'scope' => $echo]), 'no boolean "active"'];
        yield '"active" as a string' => [new JsonMockResponse(['active' => 'false', 'sub' => 'leaked']), 'no boolean "active"'];
        yield '"active" as a number' => [new JsonMockResponse(['active' => 0]), 'no boolean "active"'];
        yield 'not JSON' => [new MockResponse('<h1>' . $echo . '</h1>'), 'not a JSON object'];
        yield 'a JSON list' => [new MockResponse('["leaked"]'), 'not a JSON object'];
        yield 'the client is refused' => [new JsonMockResponse(['error' => 'invalid_client', 'error_description' => $echo], ['http_code' => 401]), 'HTTP 401'];
        yield 'the client may not introspect' => [new JsonMockResponse(['error' => 'access_denied', 'error_description' => $echo], ['http_code' => 403]), 'HTTP 403'];
        yield 'an inactive answer from a failing server' => [new JsonMockResponse(['active' => false, 'leaked' => $echo], ['http_code' => 500]), 'HTTP 500'];
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://evil.example.com/leaked']]), 'HTTP 302'];
    }

    public function testAnUnreachableAuthorizationServerSettlesNothing(): void
    {
        try {
            $this->client(new MockResponse('', ['error' => 'Could not resolve host leaked']))->isActive(self::TOKEN);
            $this->fail('The introspection must fail.');
        } catch (TokenIntrospectionException $e) {
            $this->assertStringContainsString('could not be reached', $e->getMessage());
            $this->assertNoSecretIn($e);
        }
    }

    public function testAnEndpointThatCannotBeResolvedSettlesNothing(): void
    {
        $client = new TokenIntrospectionClient($this->http(new JsonMockResponse(['active' => false])), static fn () => throw new TransportException('down'), 'mcp-gateway', self::SECRET);

        try {
            $client->isActive(self::TOKEN);
            $this->fail('The introspection must fail.');
        } catch (TokenIntrospectionException $e) {
            $this->assertStringContainsString('could not be found', $e->getMessage());
            $this->assertSame([], $this->requests);
        }
    }

    private function assertNoSecretIn(\Throwable $e): void
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            $text = $current->getMessage() . $current->getTraceAsString();
            $this->assertStringNotContainsString(self::TOKEN, $text);
            $this->assertStringNotContainsString(self::SECRET, $text);
            $this->assertStringNotContainsString(urlencode(self::SECRET), $text);
            $this->assertStringNotContainsString(base64_encode('mcp-gateway:' . urlencode(self::SECRET)), $text);
        }
    }

    private function client(MockResponse $response): TokenIntrospectionClient
    {
        return new TokenIntrospectionClient($this->http($response), self::ENDPOINT, 'mcp-gateway', self::SECRET);
    }

    private function http(MockResponse $response): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => $options['body'] ?? '', 'options' => $options];

            return $response;
        });
    }
}
