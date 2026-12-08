<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\SubjectTokenRefusedException;
use ApiToMcp\Security\TokenExchangeClient;
use ApiToMcp\Security\TokenExchangeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;

final class TokenExchangeClientTest extends TestCase
{
    private const string ENDPOINT = 'https://idp.example.com/realms/demo/protocol/openid-connect/token';
    private const string SUBJECT = 'subject.token.value';
    private const string SECRET = 's3cr3t/value with+specials';
    private const array ISSUED = ['access_token' => 'exchanged-token', 'issued_token_type' => 'urn:ietf:params:oauth:token-type:access_token', 'token_type' => 'Bearer', 'expires_in' => 300];

    /** @var list<array{method: string, url: string, headers: list<string>, body: string, options: array<string, mixed>}> */
    private array $requests = [];

    public function testTheRequestIsARfc8693ExchangeAuthenticatedWithHttpBasic(): void
    {
        $issued = $this->client(new JsonMockResponse(self::ISSUED))->exchange(self::SUBJECT, audience: 'api-platform');

        $this->assertSame('exchanged-token', $issued->accessToken);
        $this->assertSame(300, $issued->expiresIn);
        $this->assertCount(1, $this->requests);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame(self::ENDPOINT, $this->requests[0]['url']);
        $this->assertSame(0, $this->requests[0]['options']['max_redirects']);
        $this->assertContains('Content-Type: application/x-www-form-urlencoded', $this->requests[0]['headers']);
        $this->assertContains('Accept: application/json', $this->requests[0]['headers']);
        $this->assertContains('Authorization: Basic ' . base64_encode('mcp-gateway:' . urlencode(self::SECRET)), $this->requests[0]['headers']);

        parse_str($this->requests[0]['body'], $form);
        $this->assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => self::SUBJECT,
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'audience' => 'api-platform',
        ], $form);
        $this->assertStringNotContainsString(self::SECRET, $this->requests[0]['body']);
        $this->assertStringNotContainsString('client_secret', $this->requests[0]['body']);
    }

    public function testResourceAndScopeAreSentWhenGiven(): void
    {
        $issued = $this->client(new JsonMockResponse(['scope' => 'books:read'] + self::ISSUED))->exchange(self::SUBJECT, resource: 'https://api.example.com/', scope: 'books:read books:write');

        parse_str($this->requests[0]['body'], $form);
        $this->assertSame('https://api.example.com/', $form['resource']);
        $this->assertSame('books:read books:write', $form['scope']);
        $this->assertArrayNotHasKey('audience', $form);
        $this->assertSame('books:read', $issued->scope);
    }

    public function testTheEndpointMayBeResolvedOnTheFirstExchange(): void
    {
        $resolved = 0;
        $client = new TokenExchangeClient($this->http(new JsonMockResponse(self::ISSUED)), static function () use (&$resolved): string {
            ++$resolved;

            return self::ENDPOINT;
        }, 'mcp-gateway', self::SECRET);
        $this->assertSame(0, $resolved);

        $client->exchange(self::SUBJECT, audience: 'api-platform');

        $this->assertSame(self::ENDPOINT, $this->requests[0]['url']);
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('acceptedAnswers')]
    public function testAcceptedAnswers(array $answer, ?int $expiresIn): void
    {
        $issued = $this->client(new JsonMockResponse($answer + self::ISSUED))->exchange(self::SUBJECT, audience: 'api-platform');

        $this->assertSame('exchanged-token', $issued->accessToken);
        $this->assertSame($expiresIn, $issued->expiresIn);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function acceptedAnswers(): iterable
    {
        yield 'lowercase bearer' => [['token_type' => 'bearer'], 300];
        yield 'no issued_token_type' => [['issued_token_type' => null], 300];
        yield 'no expires_in' => [['expires_in' => null], null];
        yield 'expires_in as a numeric string' => [['expires_in' => '60'], 60];
        yield 'nonsensical expires_in' => [['expires_in' => -5], null];
    }

    /**
     * @param array<string, mixed> $answer
     */
    #[DataProvider('refusedAnswers')]
    public function testAnAnswerThatIsNotABearerAccessTokenIsRefused(array $answer): void
    {
        try {
            $this->client(new JsonMockResponse(array_filter($answer + self::ISSUED, static fn (mixed $value): bool => null !== $value)))->exchange(self::SUBJECT, audience: 'api-platform');
            $this->fail('The answer must be refused.');
        } catch (TokenExchangeException $e) {
            $this->assertNotInstanceOf(SubjectTokenRefusedException::class, $e);
            $this->assertNoSecretIn($e);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedAnswers(): iterable
    {
        yield 'no access_token' => [['access_token' => null]];
        yield 'empty access_token' => [['access_token' => '']];
        yield 'access_token that is not a string' => [['access_token' => ['exchanged-token']]];
        yield 'no token_type' => [['token_type' => null]];
        yield 'not usable as a bearer token' => [['token_type' => 'N_A']];
        yield 'proof of possession' => [['token_type' => 'DPoP']];
        yield 'an id token' => [['issued_token_type' => 'urn:ietf:params:oauth:token-type:id_token']];
        yield 'a refresh token' => [['issued_token_type' => 'urn:ietf:params:oauth:token-type:refresh_token']];
    }

    #[DataProvider('subjectTokenErrors')]
    public function testASubjectTokenTheAuthorizationServerNoLongerAcceptsIsItsOwnFailure(string $error, int $status): void
    {
        try {
            $this->client(new JsonMockResponse(['error' => $error, 'error_description' => 'Token ' . self::SUBJECT . ' is not active'], ['http_code' => $status]))->exchange(self::SUBJECT, audience: 'api-platform');
            $this->fail('The exchange must fail.');
        } catch (SubjectTokenRefusedException $e) {
            $this->assertSame($error, $e->error);
            $this->assertStringContainsString($error, $e->getMessage());
            $this->assertNoSecretIn($e);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function subjectTokenErrors(): iterable
    {
        yield 'invalid_grant' => ['invalid_grant', 400];
        yield 'invalid_token' => ['invalid_token', 400];
        yield 'invalid_token as a 401' => ['invalid_token', 401];
    }

    #[DataProvider('authorizationServerErrors')]
    public function testAnyOtherErrorNamesItsCodeAndNothingElse(MockResponse $response, ?string $error, string $inMessage): void
    {
        try {
            $this->client($response)->exchange(self::SUBJECT, audience: 'api-platform');
            $this->fail('The exchange must fail.');
        } catch (TokenExchangeException $e) {
            $this->assertNotInstanceOf(SubjectTokenRefusedException::class, $e);
            $this->assertSame($error, $e->error);
            $this->assertStringContainsString($inMessage, $e->getMessage());
            $this->assertNoSecretIn($e);
            $this->assertStringNotContainsString('leaked', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{MockResponse, ?string, string}>
     */
    public static function authorizationServerErrors(): iterable
    {
        $echo = 'leaked ' . self::SECRET . ' ' . self::SUBJECT;

        yield 'invalid_client' => [new JsonMockResponse(['error' => 'invalid_client', 'error_description' => $echo], ['http_code' => 401]), 'invalid_client', '"invalid_client" (HTTP 401)'];
        yield 'invalid_target' => [new JsonMockResponse(['error' => 'invalid_target', 'error_description' => $echo], ['http_code' => 400]), 'invalid_target', '"invalid_target" (HTTP 400)'];
        yield 'invalid_request' => [new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]), 'invalid_request', '"invalid_request" (HTTP 400)'];
        yield 'invalid_grant from a failing server' => [new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 500]), 'invalid_grant', '"invalid_grant" (HTTP 500)'];
        yield 'an error code that is not one' => [new JsonMockResponse(['error' => $echo], ['http_code' => 400]), null, 'HTTP 400'];
        yield 'an error that is not a string' => [new JsonMockResponse(['error' => ['leaked']], ['http_code' => 400]), null, 'HTTP 400'];
        yield 'HTML 500' => [new MockResponse('<h1>leaked ' . self::SECRET . '</h1>', ['http_code' => 500]), null, 'HTTP 500'];
        yield 'a redirect' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'https://evil.example.com/leaked']]), null, 'HTTP 302'];
        yield 'a body that is not JSON' => [new MockResponse('leaked ' . self::SUBJECT), null, 'not a JSON object'];
        yield 'a JSON list' => [new MockResponse('["leaked"]'), null, 'not a JSON object'];
    }

    public function testAnUnreachableAuthorizationServerIsNotASubjectTokenFailure(): void
    {
        try {
            $this->client(new MockResponse('', ['error' => 'Could not resolve host leaked']))->exchange(self::SUBJECT, audience: 'api-platform');
            $this->fail('The exchange must fail.');
        } catch (TokenExchangeException $e) {
            $this->assertNotInstanceOf(SubjectTokenRefusedException::class, $e);
            $this->assertNull($e->error);
            $this->assertStringContainsString('could not be reached', $e->getMessage());
            $this->assertNoSecretIn($e);
        }
    }

    public function testAnEndpointThatCannotBeResolvedIsNotASubjectTokenFailure(): void
    {
        $client = new TokenExchangeClient($this->http(new JsonMockResponse(self::ISSUED)), static fn () => throw new TransportException('down'), 'mcp-gateway', self::SECRET);

        try {
            $client->exchange(self::SUBJECT, audience: 'api-platform');
            $this->fail('The exchange must fail.');
        } catch (TokenExchangeException $e) {
            $this->assertNotInstanceOf(SubjectTokenRefusedException::class, $e);
            $this->assertSame([], $this->requests);
        }
    }

    public function testTheIssuedTokenIsNotDumped(): void
    {
        $issued = $this->client(new JsonMockResponse(self::ISSUED))->exchange(self::SUBJECT, audience: 'api-platform');

        $this->assertStringNotContainsString('exchanged-token', print_r($issued, true));
    }

    private function assertNoSecretIn(\Throwable $e): void
    {
        for ($current = $e; null !== $current; $current = $current->getPrevious()) {
            $text = $current->getMessage() . $current->getTraceAsString();
            $this->assertStringNotContainsString(self::SUBJECT, $text);
            $this->assertStringNotContainsString(self::SECRET, $text);
            $this->assertStringNotContainsString(urlencode(self::SECRET), $text);
            $this->assertStringNotContainsString(base64_encode('mcp-gateway:' . urlencode(self::SECRET)), $text);
        }
    }

    private function client(MockResponse $response): TokenExchangeClient
    {
        return new TokenExchangeClient($this->http($response), self::ENDPOINT, 'mcp-gateway', self::SECRET);
    }

    private function http(MockResponse $response): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options) use ($response): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => $options['body'] ?? '', 'options' => $options];

            return $response;
        });
    }
}
