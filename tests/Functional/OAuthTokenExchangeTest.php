<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Fixtures\RecordingLogger;
use App\Tests\Security\TokenMint;
use Jose\Component\Core\JWK;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class OAuthTokenExchangeTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string ISSUER = 'https://idp.example.com/realms/demo';
    private const string DISCOVERY = 'https://idp.example.com/realms/demo/.well-known/openid-configuration';
    private const string OAUTH_METADATA = 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo';
    private const string JWKS_URI = 'https://idp.example.com/realms/demo/certs';
    private const string TOKEN_ENDPOINT = 'https://idp.example.com/realms/demo/protocol/openid-connect/token';
    private const string INTROSPECTION_ENDPOINT = 'https://idp.example.com/realms/demo/protocol/openid-connect/token/introspect';
    private const string RESOURCE = 'https://gw.example.com/mcp';
    private const string INVALID_TOKEN = 'Bearer error="invalid_token", resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"';
    private const string CLIENT_SECRET = 'gateway-client-s3cr3t-value';
    private const array ENVIRONMENT = [
        'GATEWAY_AUTH' => 'oauth', 'OAUTH_ISSUER' => self::ISSUER, 'OAUTH_RESOURCE' => self::RESOURCE, 'OAUTH_AUDIENCE' => 'hydra-gateway',
        'UPSTREAM_AUTH' => 'exchange', 'OAUTH_CLIENT_ID' => 'hydra-gateway', 'OAUTH_CLIENT_SECRET' => self::CLIENT_SECRET, 'UPSTREAM_AUDIENCE' => 'api-platform',
    ];
    private const array READ_BOOK = ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']];
    private const array PUBLISH_BOOK = ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1', 'action' => 'publish', 'payload' => []]];

    private static JWK $key;

    private KernelBrowser $browser;
    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $identityProviderRequests = [];
    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $upstreamRequests = [];
    /** @var list<string> */
    private array $issued = [];
    /** @var list<string> exchanged tokens the upstream API no longer accepts */
    private array $refusedUpstream = [];
    private bool $upstreamRefusesEverything = false;
    /** @var (\Closure(): MockResponse)|null */
    private ?\Closure $exchangeFailure = null;
    private ?int $expiresIn = 300;
    private string $discoveryLocation = self::DISCOVERY;
    private bool $introspectionAdvertised = true;
    /** @var (\Closure(): MockResponse)|null null: the token is active */
    private ?\Closure $introspection = null;

    public static function setUpBeforeClass(): void
    {
        self::$key = TokenMint::rsaKey('key-1');
    }

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name => $value) {
            $_SERVER[$name] = $value;
        }
    }

    protected function tearDown(): void
    {
        foreach ([...array_keys(self::ENVIRONMENT), 'OAUTH_TOKEN_ENDPOINT', 'OAUTH_INTROSPECTION_ENDPOINT', 'UPSTREAM_RESOURCE', 'UPSTREAM_SCOPE'] as $name) {
            unset($_SERVER[$name]);
        }
        parent::tearDown();
    }

    public function testEveryUpstreamRequestCarriesTheExchangedTokenAndNeverTheInboundOne(): void
    {
        $this->boot();
        $token = $this->token();

        $read = $this->rpc('tools/call', self::READ_BOOK, $token);
        $published = $this->rpc('tools/call', self::PUBLISH_BOOK, $token);

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $this->assertCount(1, $this->issued);
        $this->assertContains('POST', array_column($this->upstreamRequests, 'method'));
        foreach ($this->upstreamRequests as $request) {
            $this->assertSame(['Authorization: Bearer ' . $this->issued[0]], self::authorizations($request), $request['method'] . ' ' . $request['url']);
        }
        $this->assertNoRequestCarries($token, $this->upstreamRequests);
        $this->assertNoRequestCarries(self::CLIENT_SECRET, $this->upstreamRequests);

        $exchanges = $this->exchanges();
        $this->assertCount(1, $exchanges);
        $this->assertSame('POST', $exchanges[0]['method']);
        parse_str($exchanges[0]['body'], $form);
        $this->assertSame([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => $token,
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'requested_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'audience' => 'api-platform',
        ], $form);
        $this->assertSame(['Authorization: Basic ' . base64_encode('hydra-gateway:' . self::CLIENT_SECRET)], self::authorizations($exchanges[0]));

        $others = array_values(array_filter($this->identityProviderRequests, static fn (array $request): bool => self::TOKEN_ENDPOINT !== $request['url']));
        $this->assertNotSame([], $others);
        $this->assertNoRequestCarries($token, $others);
        $this->assertNoRequestCarries(self::CLIENT_SECRET, $others);
        $this->assertNoRequestCarries(base64_encode('hydra-gateway:' . self::CLIENT_SECRET), $others);
        $this->assertSame([], $this->introspections());
    }

    public function testResourceAndScopeAreSentWhenConfigured(): void
    {
        $_SERVER['UPSTREAM_RESOURCE'] = 'https://localhost/';
        $_SERVER['UPSTREAM_SCOPE'] = 'books:read books:write';
        $this->boot();

        $this->rpc('tools/call', self::READ_BOOK, $this->token());

        parse_str($this->exchanges()[0]['body'], $form);
        $this->assertSame(['api-platform', 'https://localhost/', 'books:read books:write'], [$form['audience'], $form['resource'], $form['scope']]);
    }

    public function testEachUserGetsTheActionsTheUpstreamGivesToThem(): void
    {
        $this->boot();
        $alice = $this->token(['sub' => 'alice']);
        $bob = $this->token(['sub' => 'bob']);

        $forAlice = $this->rpc('tools/call', self::READ_BOOK, $alice);
        $forBob = $this->rpc('tools/call', self::READ_BOOK, $bob);
        $forAliceAgain = $this->rpc('tools/call', self::READ_BOOK, $alice);

        $this->assertSame(['publish'], array_column($forAlice['result']['structuredContent']['actions'] ?? [], 'action'));
        $this->assertSame(['archive'], array_column($forBob['result']['structuredContent']['actions'] ?? [], 'action'));
        $this->assertSame(['publish'], array_column($forAliceAgain['result']['structuredContent']['actions'] ?? [], 'action'));
        $this->assertCount(2, $this->issued);
        $this->assertStringContainsString('alice', $this->issued[0]);
        $this->assertStringContainsString('bob', $this->issued[1]);

        $this->upstreamRequests = [];
        $published = $this->rpc('tools/call', self::PUBLISH_BOOK, $alice);

        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $posts = array_values(array_filter($this->upstreamRequests, static fn (array $request): bool => 'POST' === $request['method']));
        $this->assertSame(['https://localhost/books/1/publication'], array_column($posts, 'url'));
        $this->assertSame(['Authorization: Bearer ' . $this->issued[0]], self::authorizations($posts[0]));

        $this->upstreamRequests = [];
        $refused = $this->rpc('tools/call', self::PUBLISH_BOOK, $bob);

        $this->assertTrue($refused['result']['isError'] ?? false, 'The upstream API does not offer "publish" to bob.');
        $this->assertNotContains('https://localhost/books/1/publication', array_column($this->upstreamRequests, 'url'));
        foreach ($this->upstreamRequests as $request) {
            $this->assertSame(['Authorization: Bearer ' . $this->issued[1]], self::authorizations($request));
        }
    }

    public function testAnExchangedTokenIsKeptAcrossRequestsForItsLifetime(): void
    {
        self::mockTime();
        $this->boot();
        $token = $this->token(['exp' => time() + 3600]);

        $this->rpc('tools/call', self::READ_BOOK, $token);
        self::mockTime('+269 seconds');
        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->assertCount(1, $this->exchanges());

        self::mockTime('+1 second');
        $read = $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertCount(2, $this->exchanges());
        $this->assertContains('Authorization: Bearer ' . $this->issued[1], self::authorizations(end($this->upstreamRequests)));
    }

    public function testAnExchangedTokenIsNotKeptLongerThanTheInboundOne(): void
    {
        self::mockTime();
        $this->boot();
        $token = $this->token(['exp' => time() + 100]);

        $this->rpc('tools/call', self::READ_BOOK, $token);
        self::mockTime('+70 seconds');
        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertCount(2, $this->exchanges());
    }

    public function testAnExchangedTokenWithoutALifetimeIsKeptForTheRequestItWasIssuedInAndNoLonger(): void
    {
        $this->expiresIn = null;
        $this->boot();
        $token = $this->token();

        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertGreaterThan(1, \count($this->upstreamRequests));
        $this->assertCount(1, $this->exchanges());
        foreach ($this->upstreamRequests as $request) {
            $this->assertSame(['Authorization: Bearer ' . $this->issued[0]], self::authorizations($request), $request['method'] . ' ' . $request['url']);
        }

        $this->upstreamRequests = [];
        $read = $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertNotSame([], $this->upstreamRequests);
        $this->assertCount(2, $this->exchanges());
        foreach ($this->upstreamRequests as $request) {
            $this->assertSame(['Authorization: Bearer ' . $this->issued[1]], self::authorizations($request), $request['method'] . ' ' . $request['url']);
        }
    }

    public function testTwoTokensOfOneSubjectAreExchangedSeparately(): void
    {
        $this->boot();
        $first = $this->token(['jti' => 'a1']);
        $second = $this->token(['jti' => 'a2']);

        $this->rpc('tools/call', self::READ_BOOK, $first);
        $this->rpc('tools/call', self::READ_BOOK, $second);
        $this->rpc('tools/call', self::READ_BOOK, $first);

        $subjects = array_map(static function (array $request): string {
            parse_str($request['body'], $form);

            return $form['subject_token'];
        }, $this->exchanges());
        $this->assertSame([$first, $second], $subjects);
    }

    public function testNothingIsExchangedForARequestThatDoesNotCallTheUpstream(): void
    {
        $this->boot();

        $this->rpc('tools/list', token: $this->token());

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertSame([], $this->exchanges());
    }

    public function testAKeptTokenTheUpstreamRefusesIsExchangedAgainAndTheRequestRetriedOnce(): void
    {
        $this->boot();
        $token = $this->token();
        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->refusedUpstream[] = $this->issued[0];
        $this->upstreamRequests = [];

        $read = $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertCount(2, $this->issued);
        $book = array_values(array_filter($this->upstreamRequests, static fn (array $request): bool => 'https://localhost/books/1' === $request['url']));
        $this->assertSame([['Authorization: Bearer ' . $this->issued[0]], ['Authorization: Bearer ' . $this->issued[1]]], array_map(self::authorizations(...), $book));

        $this->upstreamRequests = [];
        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertCount(2, $this->issued, 'The new token replaced the refused one.');
        $this->assertNotContains('Authorization: Bearer ' . $this->issued[0], array_merge(...array_map(self::authorizations(...), $this->upstreamRequests)));
    }

    public function testATokenExchangedForThisRequestIsNotExchangedAgainWhenTheUpstreamRefusesIt(): void
    {
        $this->upstreamRefusesEverything = true;
        $this->boot();

        $read = $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode(), 'An upstream that refuses a token it was just issued is an upstream error, not a gateway challenge.');
        $this->assertTrue($read['result']['isError'] ?? false, json_encode($read));
        $this->assertCount(1, $this->issued);
        $this->assertCount(1, array_keys(array_column($this->upstreamRequests, 'url'), 'https://localhost/books/1', true));
    }

    public function testTheRetryHappensOnceThenTheUpstreamErrorIsSurfaced(): void
    {
        $this->boot();
        $token = $this->token();
        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->upstreamRefusesEverything = true;
        $this->upstreamRequests = [];

        $read = $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertTrue($read['result']['isError'] ?? false, json_encode($read));
        $this->assertCount(2, $this->issued);
        $this->assertCount(2, array_keys(array_column($this->upstreamRequests, 'url'), 'https://localhost/books/1', true));
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('subjectTokenRefusals')]
    public function testASubjectTokenTheAuthorizationServerRefusesIsChallengedLikeAnInvalidToken(string $method, array $params, string $error): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => $error, 'error_description' => 'Session not active'], ['http_code' => 400]);
        $this->boot();

        $this->rpc($method, $params, $this->token());

        $response = $this->browser->getResponse();
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(self::INVALID_TOKEN, $response->headers->get('WWW-Authenticate'));
        $this->assertSame('WWW-Authenticate', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('', (string) $response->getContent());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertCount(1, $this->exchanges());
        $this->assertSame([], $this->introspections());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function subjectTokenRefusals(): iterable
    {
        yield 'read, invalid_grant' => ['tools/call', self::READ_BOOK, 'invalid_grant'];
        yield 'invoke, invalid_grant' => ['tools/call', self::PUBLISH_BOOK, 'invalid_grant'];
        yield 'read, invalid_token' => ['tools/call', self::READ_BOOK, 'invalid_token'];
    }

    /**
     * @param \Closure(): MockResponse $failure
     */
    #[DataProvider('authorizationServerFailures')]
    public function testAnAuthorizationServerThatDoesNotIssueATokenIsAGatewayFailure(\Closure $failure, string $inBody, int $introspections = 0): void
    {
        $this->exchangeFailure = $failure;
        $this->boot();
        $token = $this->token();

        $this->rpc('tools/call', self::READ_BOOK, $token);

        $response = $this->browser->getResponse();
        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertStringContainsString($inBody, (string) $response->getContent());
        $this->assertStringNotContainsString($token, (string) $response->getContent());
        $this->assertStringNotContainsString('leaked', (string) $response->getContent());
        $this->assertStringNotContainsString(self::CLIENT_SECRET, (string) $response->getContent());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertCount($introspections, $this->introspections());
    }

    /**
     * @return iterable<string, array{0: \Closure(): MockResponse, 1: string, 2?: int}>
     */
    public static function authorizationServerFailures(): iterable
    {
        yield 'invalid_client' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_client', 'error_description' => 'leaked ' . self::CLIENT_SECRET], ['http_code' => 401]), 'invalid_client'];
        yield 'invalid_target' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_target', 'error_description' => 'leaked'], ['http_code' => 400]), 'invalid_target'];
        yield 'invalid_request' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request', 'error_description' => 'leaked'], ['http_code' => 400]), 'invalid_request', 1];
        yield 'access_denied' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'access_denied', 'error_description' => 'leaked'], ['http_code' => 403]), 'access_denied'];
        yield '500' => [static fn (): MockResponse => new MockResponse('leaked stack trace', ['http_code' => 500]), 'HTTP 500'];
        yield 'unreachable' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused']), 'could not be reached'];
        yield 'not a bearer token' => [static fn (): MockResponse => new JsonMockResponse(['access_token' => 'leaked', 'token_type' => 'N_A']), 'Bearer'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('ambiguousRefusals')]
    public function testAnExchangeRefusedAsInvalidRequestIsSettledByIntrospectingTheSubjectToken(string $method, array $params): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request', 'error_description' => 'Invalid token'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false]);
        $this->boot();
        $token = $this->token();

        $this->rpc($method, $params, $token);

        $response = $this->browser->getResponse();
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(self::INVALID_TOKEN, $response->headers->get('WWW-Authenticate'));
        $this->assertSame('WWW-Authenticate', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('', (string) $response->getContent());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertCount(1, $this->exchanges());

        $introspections = $this->introspections();
        $this->assertCount(1, $introspections);
        $this->assertSame('POST', $introspections[0]['method']);
        parse_str($introspections[0]['body'], $form);
        $this->assertSame(['token' => $token, 'token_type_hint' => 'access_token'], $form);
        $this->assertSame(['Authorization: Basic ' . base64_encode('hydra-gateway:' . self::CLIENT_SECRET)], self::authorizations($introspections[0]));

        $others = array_values(array_filter($this->identityProviderRequests, static fn (array $request): bool => !\in_array($request['url'], [self::TOKEN_ENDPOINT, self::INTROSPECTION_ENDPOINT], true)));
        $this->assertNoRequestCarries($token, $others);
        $this->assertNoRequestCarries(self::CLIENT_SECRET, $others);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function ambiguousRefusals(): iterable
    {
        yield 'read' => ['tools/call', self::READ_BOOK];
        yield 'invoke' => ['tools/call', self::PUBLISH_BOOK];
    }

    public function testAnInactiveSubjectTokenIsIntrospectedAgainOnTheNextRequest(): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false]);
        $this->boot();
        $token = $this->token();

        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertCount(2, $this->exchanges());
        $this->assertCount(2, $this->introspections());
    }

    public function testAnActiveSubjectTokenWhoseExchangeIsRefusedAsInvalidRequestIsAGatewayFailure(): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request', 'error_description' => 'Requested audience not available'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => true, 'sub' => 'alice', 'email' => 'introspected-claim@example.com']);
        $this->boot();

        $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $response = $this->browser->getResponse();
        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertStringContainsString('invalid_request', (string) $response->getContent());
        $this->assertStringNotContainsString('introspected-claim', (string) $response->getContent());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertCount(1, $this->exchanges());
        $this->assertCount(1, $this->introspections());
    }

    public function testWithoutAnIntrospectionEndpointAnExchangeRefusedAsInvalidRequestIsAGatewayFailure(): void
    {
        $this->introspectionAdvertised = false;
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false]);
        $this->boot();

        $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $response = $this->browser->getResponse();
        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertStringContainsString('invalid_request', (string) $response->getContent());
        $this->assertCount(1, $this->exchanges());
        $this->assertSame([], $this->introspections());
    }

    /**
     * @param \Closure(): MockResponse $answer
     */
    #[DataProvider('introspectionFailures')]
    public function testAnIntrospectionThatDoesNotSettleTheDoubtIsAGatewayFailure(\Closure $answer): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]);
        $this->introspection = $answer;
        $this->boot();
        $token = $this->token();

        $this->rpc('tools/call', self::READ_BOOK, $token);

        $response = $this->browser->getResponse();
        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertStringContainsString('invalid_request', (string) $response->getContent());
        $this->assertStringNotContainsString('leaked', (string) $response->getContent());
        $this->assertStringNotContainsString($token, (string) $response->getContent());
        $this->assertSame([], $this->upstreamRequests);
        $this->assertCount(1, $this->exchanges());
        $this->assertCount(1, $this->introspections());
    }

    /**
     * @return iterable<string, array{\Closure(): MockResponse}>
     */
    public static function introspectionFailures(): iterable
    {
        yield 'unreachable' => [static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])];
        yield 'the gateway client is refused' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_client', 'error_description' => 'leaked'], ['http_code' => 401])];
        yield 'the gateway client may not introspect' => [static fn (): MockResponse => new JsonMockResponse(['error' => 'access_denied', 'error_description' => 'leaked'], ['http_code' => 403])];
        yield '500 that says inactive' => [static fn (): MockResponse => new JsonMockResponse(['active' => false, 'leaked' => 'leaked'], ['http_code' => 500])];
        yield 'not JSON' => [static fn (): MockResponse => new MockResponse('<h1>leaked</h1>')];
        yield 'no "active"' => [static fn (): MockResponse => new JsonMockResponse(['sub' => 'leaked'])];
        yield '"active" that is not a boolean' => [static fn (): MockResponse => new JsonMockResponse(['active' => 'false', 'sub' => 'leaked'])];
    }

    public function testAConfiguredIntrospectionEndpointIsUsedInsteadOfTheDiscoveredOne(): void
    {
        $_SERVER['OAUTH_INTROSPECTION_ENDPOINT'] = 'https://sts.example.com/introspect';
        $this->introspectionAdvertised = false;
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false]);
        $this->boot();

        $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame([], $this->introspections());
        $this->assertCount(1, array_keys(array_column($this->identityProviderRequests, 'url'), 'https://sts.example.com/introspect', true));
    }

    public function testAKeptTokenTheUpstreamRefusesAndAnInactiveSubjectTokenIsChallenged(): void
    {
        $this->boot();
        $token = $this->token();
        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->refusedUpstream[] = $this->issued[0];
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request'], ['http_code' => 400]);
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false]);

        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::INVALID_TOKEN, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertCount(1, $this->introspections());
    }

    public function testAnAuthorizationServerThatHandsBackTheInboundTokenIsAGatewayFailure(): void
    {
        $this->boot();
        $token = $this->token();
        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 300]);

        $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(503, $this->browser->getResponse()->getStatusCode());
        $this->assertSame([], $this->upstreamRequests);
    }

    public function testTheGatewayRecoversOnceTheAuthorizationServerDoes(): void
    {
        $this->exchangeFailure = static fn (): MockResponse => new MockResponse('', ['http_code' => 500]);
        $this->boot();
        $token = $this->token();
        $this->rpc('tools/call', self::READ_BOOK, $token);
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode());

        $this->exchangeFailure = null;
        $read = $this->rpc('tools/call', self::READ_BOOK, $token);

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(['publish'], array_column($read['result']['structuredContent']['actions'] ?? [], 'action'));
    }

    public function testTheTokenEndpointIsTheOneOfTheOAuthMetadataDocumentWhenThereIsNoOpenIdOne(): void
    {
        $this->discoveryLocation = self::OAUTH_METADATA;
        $this->boot();

        $read = $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertCount(1, $this->exchanges());
    }

    public function testAConfiguredTokenEndpointIsUsedInsteadOfTheDiscoveredOne(): void
    {
        $_SERVER['OAUTH_TOKEN_ENDPOINT'] = 'https://sts.example.com/token';
        $this->boot();

        $read = $this->rpc('tools/call', self::READ_BOOK, $this->token());

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertSame([], $this->exchanges());
        $this->assertContains('https://sts.example.com/token', array_column($this->identityProviderRequests, 'url'));
    }

    public function testNoTokenNorSecretIsLoggedOnAnyFailurePath(): void
    {
        $this->boot();
        $token = $this->token();
        $secrets = [self::CLIENT_SECRET, base64_encode('hydra-gateway:' . self::CLIENT_SECRET)];
        $responses = '';
        $attempt = function (string $inbound) use (&$secrets, &$responses): void {
            $secrets = [...$secrets, $inbound, ...array_filter(explode('.', $inbound), static fn (string $part): bool => \strlen($part) > 16)];
            $this->rpc('tools/call', self::READ_BOOK, $inbound);
            $responses .= $this->browser->getResponse()->getContent() . "\n";
        };

        $attempt(TokenMint::rs256(TokenMint::rsaKey('key-1'), self::claims()));
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode(), 'bad signature');
        $attempt($this->token(['iat' => time() - 900, 'exp' => time() - 600]));
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode(), 'expired');

        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_grant', 'error_description' => 'leaked ' . $token], ['http_code' => 400]);
        $attempt($token);
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode(), 'exchange invalid_grant');

        $this->exchangeFailure = static fn (): MockResponse => new MockResponse('leaked ' . $token . ' ' . self::CLIENT_SECRET, ['http_code' => 500]);
        $attempt($token);
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode(), 'exchange 500');

        $this->exchangeFailure = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_request', 'error_description' => 'leaked ' . $token], ['http_code' => 400]);
        $secrets[] = 'introspected-claim-value';
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => false, 'sub' => 'introspected-claim-value', 'echo' => $token . ' ' . self::CLIENT_SECRET]);
        $attempt($token);
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode(), 'exchange invalid_request, inactive');
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['active' => true, 'sub' => 'introspected-claim-value', 'echo' => $token . ' ' . self::CLIENT_SECRET]);
        $attempt($token);
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode(), 'exchange invalid_request, active');
        $this->introspection = static fn (): MockResponse => new JsonMockResponse(['error' => 'invalid_client', 'error_description' => 'introspected-claim-value ' . $token . ' ' . self::CLIENT_SECRET], ['http_code' => 401]);
        $attempt($token);
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode(), 'exchange invalid_request, introspection refused');
        $this->introspection = static fn (): MockResponse => new MockResponse('introspected-claim-value ' . $token . ' ' . self::CLIENT_SECRET);
        $attempt($token);
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode(), 'exchange invalid_request, introspection not JSON');
        $this->assertCount(4, $this->introspections());

        $this->exchangeFailure = null;
        $attempt($token);
        $this->refusedUpstream[] = $this->issued[0];
        $attempt($token);
        $this->assertCount(2, $this->issued, 'upstream 401 with retry');
        $this->upstreamRefusesEverything = true;
        $attempt($token);
        $this->assertCount(3, $this->issued, 'upstream 401 after the retry');

        $logs = self::getContainer()->get(RecordingLogger::class)->lines;
        foreach (['Refused an access token.', 'no longer accepts the token of the caller', 'No token could be obtained for the upstream API.', '"introspection":"inactive"', '"introspection":"active"', 'refused the token introspection (HTTP 401)'] as $expected) {
            $this->assertStringContainsString($expected, implode("\n", $logs));
        }
        foreach ([...$secrets, ...$this->issued] as $secret) {
            foreach ($logs as $line) {
                $this->assertStringNotContainsString($secret, $line);
            }
            $this->assertStringNotContainsString($secret, $responses);
        }
    }

    private function boot(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get('cache.app')->clear();
        self::getContainer()->set('hydra.client.scoping', $this->upstream());
        self::getContainer()->set('oauth.identity_provider.client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->identityProviderRequests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => \is_string($options['body'] ?? null) ? $options['body'] : ''];

            return match ($url) {
                $this->discoveryLocation => new JsonMockResponse(['issuer' => self::ISSUER, 'jwks_uri' => self::JWKS_URI, 'token_endpoint' => self::TOKEN_ENDPOINT] + ($this->introspectionAdvertised ? ['introspection_endpoint' => self::INTROSPECTION_ENDPOINT] : [])),
                self::JWKS_URI => new JsonMockResponse(['keys' => [self::$key->toPublic()->jsonSerialize()]]),
                self::TOKEN_ENDPOINT, 'https://sts.example.com/token' => $this->exchange($options['body']),
                self::INTROSPECTION_ENDPOINT, 'https://sts.example.com/introspect' => null === $this->introspection ? new JsonMockResponse(['active' => true]) : ($this->introspection)(),
                default => new JsonMockResponse([], ['http_code' => 404]),
            };
        }));
    }

    private function exchange(string $body): MockResponse
    {
        if (null !== $this->exchangeFailure) {
            return ($this->exchangeFailure)();
        }

        parse_str($body, $form);
        $claims = json_decode(base64_decode(strtr(explode('.', $form['subject_token'])[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
        $this->issued[] = $issued = \sprintf('exchanged-for-%s-%d-%s', $claims['sub'], \count($this->issued) + 1, bin2hex(random_bytes(12)));

        return new JsonMockResponse(array_filter([
            'access_token' => $issued,
            'issued_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'token_type' => 'Bearer',
            'expires_in' => $this->expiresIn,
        ]));
    }

    /**
     * @return list<array{method: string, url: string, headers: list<string>, body: string}>
     */
    private function exchanges(): array
    {
        return array_values(array_filter($this->identityProviderRequests, static fn (array $request): bool => self::TOKEN_ENDPOINT === $request['url']));
    }

    /**
     * @return list<array{method: string, url: string, headers: list<string>, body: string}>
     */
    private function introspections(): array
    {
        return array_values(array_filter($this->identityProviderRequests, static fn (array $request): bool => self::INTROSPECTION_ENDPOINT === $request['url']));
    }

    /**
     * @param array{headers: list<string>} $request
     *
     * @return list<string>
     */
    private static function authorizations(array $request): array
    {
        return array_values(array_filter($request['headers'], static fn (string $line): bool => 1 === preg_match('/^(proxy-)?authorization:/i', $line)));
    }

    /**
     * @param list<array{method: string, url: string, headers: list<string>, body: string}> $requests
     */
    private function assertNoRequestCarries(string $secret, array $requests): void
    {
        $this->assertNotSame([], $requests);
        $needles = [$secret, ...array_filter(explode('.', $secret), static fn (string $part): bool => \strlen($part) > 16)];

        foreach ($requests as $request) {
            $haystack = $request['method'] . ' ' . $request['url'] . "\n" . implode("\n", $request['headers']) . "\n\n" . $request['body'];
            foreach ($needles as $needle) {
                $this->assertStringNotContainsString($needle, $haystack);
                $this->assertStringNotContainsString($needle, urldecode($haystack));
            }
        }
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed>
     */
    private static function claims(array $claims = []): array
    {
        return $claims + ['iss' => self::ISSUER, 'sub' => 'alice', 'aud' => 'hydra-gateway', 'iat' => time() - 10, 'exp' => time() + 300];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function token(array $claims = []): string
    {
        return TokenMint::rs256(self::$key, self::claims($claims));
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     *
     * @phpstan-impure the upstream and the authorization server it reaches record what they receive
     */
    private function rpc(string $method, array $params = [], ?string $token = null): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
        ];
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => $method];
        if (isset($params['name'])) {
            $headers['HTTP_MCP_NAME'] = $params['name'];
        }
        if (null !== $token) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        $this->browser->request('POST', '/mcp', [], [], $headers, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));

        $response = $this->browser->getResponse();
        if (Response::HTTP_OK !== $response->getStatusCode()) {
            return [];
        }

        $body = $response->getContent();
        if (false === $body) {
            ob_start();
            $response->sendContent();
            $body = (string) ob_get_clean();
        }
        if (str_contains($response->headers->get('Content-Type', ''), 'text/event-stream')) {
            preg_match_all('/^data: (.+)$/m', $body, $events);
            $body = end($events[1]) ?: '{}';
        }

        return json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
    }

    private function upstream(): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $body = $options['body'] ?? '';
            $this->upstreamRequests[] = $request = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => \is_string($body) ? $body : json_encode($options['json'] ?? null)];

            $credential = substr(self::authorizations($request)[0] ?? '', \strlen('Authorization: Bearer '));
            if ($this->upstreamRefusesEverything || !\in_array($credential, $this->issued, true) || \in_array($credential, $this->refusedUpstream, true)) {
                return new MockResponse('{"detail":"Full authentication is required."}', ['http_code' => 401, 'response_headers' => ['content-type' => 'application/problem+json']]);
            }
            $action = str_contains($credential, '-alice-') ? ['PublishAction', '/books/1/publication'] : ['ArchiveAction', '/books/1/archive'];

            return match ($url) {
                'https://localhost/books/1' => new MockResponse(json_encode([
                    '@context' => [
                        '@vocab' => 'https://localhost/credential-docs.jsonld#',
                        'potentialAction' => ['@id' => 'https://schema.org/potentialAction', '@context' => ['@vocab' => 'https://schema.org/']],
                    ],
                    '@id' => '/books/1',
                    '@type' => 'Book',
                    'status' => 'draft',
                    'potentialAction' => [[
                        '@type' => $action[0],
                        'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $action[1], 'httpMethod' => 'POST'],
                    ]],
                ]), ['response_headers' => ['content-type' => 'application/ld+json', 'link' => ['<https://localhost/credential-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]]),
                'https://localhost/books/1/publication', 'https://localhost/books/1/archive' => new MockResponse('{"status":"done"}'),
                'https://localhost/credential-docs.jsonld' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/credential-docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Book',
                        '@type' => 'Class',
                        'title' => 'Book',
                        'supportedOperation' => [['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook']],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }
}
