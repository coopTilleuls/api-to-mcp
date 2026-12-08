<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiToMcp\Auth\AuthenticatedCaller;
use ApiToMcp\Tests\Security\TokenMint;
use Jose\Component\Core\JWK;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;

final class OAuthResourceServerTest extends WebTestCase
{
    private const string ISSUER = 'https://idp.example.com/realms/demo';
    private const string DISCOVERY = 'https://idp.example.com/realms/demo/.well-known/openid-configuration';
    private const string JWKS_URI = 'https://idp.example.com/realms/demo/certs';
    private const string RESOURCE = 'https://gw.example.com/mcp';
    private const string CHALLENGE = 'Bearer resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"';
    private const string INVALID_TOKEN = 'Bearer error="invalid_token", resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"';
    private const array ENVIRONMENT = ['GATEWAY_AUTH' => 'oauth', 'OAUTH_ISSUER' => self::ISSUER, 'OAUTH_RESOURCE' => self::RESOURCE, 'OAUTH_AUDIENCE' => self::RESOURCE . ',mcp-gateway', 'UPSTREAM_AUTH' => 'none'];
    private const array READ_BOOK = ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']];

    private static JWK $key;
    private static JWK $rotated;

    private KernelBrowser $browser;
    /** @var list<JWK> */
    private array $publishedKeys;
    /** @var list<string> */
    private array $identityProviderRequests = [];
    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $upstreamRequests = [];
    private bool $identityProviderDown = false;
    private ?string $origin = null;
    private ?string $host = null;

    public static function setUpBeforeClass(): void
    {
        self::$key = TokenMint::rsaKey('key-1');
        self::$rotated = TokenMint::rsaKey('key-2');
    }

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name => $value) {
            $_SERVER[$name] = $value;
        }
        $this->publishedKeys = [self::$key];

        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::getContainer()->get('cache.app')->clear();
        self::getContainer()->set('api_to_mcp.upstream_client.scoping', $this->upstream());
        self::getContainer()->set('api_to_mcp.identity_provider.client', new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->identityProviderRequests[] = $url;
            if ($this->identityProviderDown) {
                return new JsonMockResponse([], ['http_code' => 503]);
            }

            return match ($url) {
                self::DISCOVERY => new JsonMockResponse(['issuer' => self::ISSUER, 'jwks_uri' => self::JWKS_URI]),
                self::JWKS_URI => new JsonMockResponse(['keys' => array_map(static fn (JWK $key): array => $key->toPublic()->jsonSerialize(), $this->publishedKeys)]),
                default => new JsonMockResponse([], ['http_code' => 404]),
            };
        }));
    }

    protected function tearDown(): void
    {
        foreach (self::ENVIRONMENT as $name => $value) {
            unset($_SERVER[$name]);
        }
        unset($_SERVER['MCP_CORS_ALLOW_ORIGIN']);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('withoutCredentials')]
    public function testARequestWithoutBearerTokenIsChallengedBeforeAnyUpstreamCall(string $method, array $params, ?string $authorization): void
    {
        $this->rpc($method, $params, $authorization);

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::CHALLENGE, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertSame([], $this->upstreamRequests);
        $this->assertSame([], $this->identityProviderRequests);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, ?string}>
     */
    public static function withoutCredentials(): iterable
    {
        yield 'tool call' => ['tools/call', self::READ_BOOK, null];
        yield 'tool list' => ['tools/list', [], null];
        yield 'basic scheme' => ['tools/call', self::READ_BOOK, 'Basic Zm9vOmJhcg=='];
        yield 'bearer without a token' => ['tools/call', self::READ_BOOK, 'Bearer'];
    }

    public function testABrowserScriptMayReadTheChallenge(): void
    {
        $this->rpc('tools/list');
        $this->assertSame('WWW-Authenticate', $this->browser->getResponse()->headers->get('Access-Control-Expose-Headers'));

        $this->rpc('tools/list', authorization: 'Bearer ' . $this->expiredToken());
        $this->assertSame('WWW-Authenticate', $this->browser->getResponse()->headers->get('Access-Control-Expose-Headers'));
    }

    public function testAnIdentityProviderOutageIsNotAnInvalidToken(): void
    {
        $this->identityProviderDown = true;

        $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $this->token());

        $this->assertSame(503, $this->browser->getResponse()->getStatusCode());
        $this->assertFalse($this->browser->getResponse()->headers->has('WWW-Authenticate'));
        $this->assertSame([], $this->upstreamRequests);

        $this->identityProviderDown = false;
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    public function testTheStreamOfTheEndpointIsProtectedToo(): void
    {
        $this->browser->request('GET', '/mcp', server: ['HTTP_ACCEPT' => 'text/event-stream']);

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::CHALLENGE, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testTheHostOfTheResourceIsAcceptedWithoutAnyHostSetting(): void
    {
        $this->host = 'gw.example.com';

        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());

        $this->host = 'localhost';
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    public function testAnotherHostIsStillRefusedInOAuthMode(): void
    {
        $this->host = 'evil.example.net';

        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());

        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());
    }

    public function testAValidTokenReachesTheTools(): void
    {
        $read = $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $this->token());

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertContains('https://localhost/books/1', array_column($this->upstreamRequests, 'url'));
        $this->assertSame([self::DISCOVERY, self::JWKS_URI], $this->identityProviderRequests);
    }

    public function testAnAuthenticatedRequestDoesNotAuthenticateTheNextOne(): void
    {
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());

        $this->rpc('tools/list');

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::CHALLENGE, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testATokenWhoseAudienceIsTheResourceUriIsAccepted(): void
    {
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token(['aud' => [self::RESOURCE, 'account']]));

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    #[DataProvider('refusedTokens')]
    public function testARefusedTokenIsAnInvalidTokenAndNothingGoesUpstream(string $forgery): void
    {
        $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $this->{$forgery}());

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::INVALID_TOKEN, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertSame([], $this->upstreamRequests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'issued for the upstream API' => ['tokenForTheUpstreamApi'];
        yield 'without an audience' => ['tokenWithoutAudience'];
        yield 'another issuer' => ['tokenOfAnotherIssuer'];
        yield 'expired' => ['expiredToken'];
        yield 'not valid yet' => ['tokenNotValidYet'];
        yield 'alg none' => ['unsignedToken'];
        yield 'HS256 keyed with the public key' => ['hmacToken'];
        yield 'signed by a key the issuer does not publish' => ['tokenOfAnotherKey'];
        yield 'opaque' => ['opaqueToken'];
    }

    public function testARotatedKeyCostsOneFetchOfTheKeySet(): void
    {
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->publishedKeys = [self::$rotated];

        $this->rpc('tools/list', authorization: 'Bearer ' . TokenMint::rs256(self::$rotated, self::claims()));
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());

        $this->rpc('tools/list', authorization: 'Bearer ' . TokenMint::rs256(TokenMint::rsaKey('stranger'), self::claims()));
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());

        $this->assertSame([self::DISCOVERY, self::JWKS_URI, self::DISCOVERY, self::JWKS_URI], $this->identityProviderRequests);
    }

    public function testAKeyLocationNamedByTheTokenIsNotFetched(): void
    {
        $attacker = TokenMint::rsaKey('attacker');

        $this->rpc('tools/list', authorization: 'Bearer ' . TokenMint::rs256($attacker, self::claims(), ['jku' => 'https://evil.example.com/jwks.json']));

        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertNotSame([], $this->identityProviderRequests);
        $this->assertSame([], array_diff($this->identityProviderRequests, [self::DISCOVERY, self::JWKS_URI]));
    }

    public function testTheInboundTokenNeverReachesTheUpstream(): void
    {
        $token = $this->token();

        $read = $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $token);
        $published = $this->rpc('tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1', 'action' => 'publish', 'payload' => new \stdClass()]], 'Bearer ' . $token);

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $this->assertContains('POST', array_column($this->upstreamRequests, 'method'));
        $this->assertNoUpstreamRequestCarries($token);
        $this->assertSame([], $this->upstreamAuthorizations(), 'No upstream authorization is configured: none is sent.');
    }

    public function testTheCallerIsTheSecurityUser(): void
    {
        $token = $this->token(['scope' => 'openid books:read', 'exp' => $expiry = time() + 300]);

        $this->rpc('tools/list', authorization: 'Bearer ' . $token);

        $caller = self::getContainer()->get('security.token_storage')->getToken()?->getUser();
        $this->assertInstanceOf(AuthenticatedCaller::class, $caller);
        $this->assertSame(self::ISSUER, $caller->issuer);
        $this->assertSame('alice', $caller->subject);
        $this->assertSame('alice', $caller->getUserIdentifier());
        $this->assertSame($token, $caller->token);
        $this->assertSame($expiry, $caller->expiresAt->getTimestamp());
        $this->assertSame(['openid', 'books:read'], $caller->scopes);
        $this->assertStringNotContainsString($token, print_r($caller, true) . var_export($caller->__debugInfo(), true));
    }

    public function testALegacySessionOnlyServesTheSubjectThatOpenedIt(): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        $initialize = ['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0']]];
        $this->browser->request('POST', '/mcp', [], [], $headers + ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token(['jti' => 'a1'])], json_encode($initialize, \JSON_THROW_ON_ERROR));
        $session = $this->browser->getResponse()->headers->get('Mcp-Session-Id');
        $this->assertNotNull($session);

        $statuses = [];
        foreach ([$this->token(['sub' => 'bob']), $this->token(['jti' => 'a2'])] as $token) {
            $this->browser->request('POST', '/mcp', [], [], $headers + ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_MCP_SESSION_ID' => $session], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], \JSON_THROW_ON_ERROR));
            $statuses[] = $this->browser->getResponse()->getStatusCode();
        }

        $this->assertSame([404, 200], $statuses);
    }

    public function testApiDocumentationIsCachedPerSubjectNotPerToken(): void
    {
        $tokens = [$this->token(['jti' => 'a1']), $this->token(['sub' => 'bob']), $this->token(['jti' => 'a2', 'exp' => time() + 900])];
        $this->assertNotSame($tokens[0], $tokens[2]);

        foreach ($tokens as $token) {
            $read = $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $token);
            $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        }

        $this->assertCount(3, array_keys(array_column($this->upstreamRequests, 'url'), 'https://localhost/books/1', true));
        $this->assertCount(2, array_keys(array_column($this->upstreamRequests, 'url'), 'https://localhost/credential-docs.jsonld', true));
    }

    /**
     * Every later outbound mode keeps this assertion: whatever the gateway sends upstream, it is never what the client sent to the gateway.
     */
    public function testWithoutAllowedOriginsAPreflightIsChallengedAndNoAnswerNamesAnOrigin(): void
    {
        $this->origin = 'https://app.example.com';

        $this->preflight();
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertNoCorsGrant();

        $this->rpc('tools/list');
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertNoCorsGrant();
        $this->assertFalse($this->browser->getResponse()->headers->has('Vary'));
    }

    public function testAPreflightFromAnAllowedOriginIsAnsweredWithoutAuthentication(): void
    {
        $_SERVER['MCP_CORS_ALLOW_ORIGIN'] = 'https://other.example.com, https://app.example.com';
        $this->origin = 'https://app.example.com';

        $this->preflight('authorization, content-type, mcp-protocol-version, mcp-method, mcp-param-uri');

        $response = $this->browser->getResponse();
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://app.example.com', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(['Origin'], $response->getVary());
        $this->assertSame('GET, POST, DELETE', $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame('Accept, Authorization, Content-Type, Last-Event-ID, Mcp-Protocol-Version, Mcp-Session-Id, Mcp-Method, Mcp-Name, mcp-param-uri', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('Mcp-Session-Id, WWW-Authenticate, Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('600', $response->headers->get('Access-Control-Max-Age'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertSame([], $this->upstreamRequests);
        $this->assertSame([], $this->identityProviderRequests);
    }

    public function testAnOriginOutsideTheListIsNotGrantedAnything(): void
    {
        $_SERVER['MCP_CORS_ALLOW_ORIGIN'] = 'https://app.example.com';
        $this->origin = 'https://evil.example.com';

        $this->preflight();
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertNoCorsGrant();

        $this->rpc('tools/list');
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertNoCorsGrant();

        $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $this->token());
        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());
        $this->assertNoCorsGrant();
        $this->assertSame([], $this->upstreamRequests);
    }

    public function testAnOptionsRequestThatIsNotAPreflightStaysProtected(): void
    {
        $_SERVER['MCP_CORS_ALLOW_ORIGIN'] = 'https://app.example.com';

        $this->browser->request('OPTIONS', '/mcp', server: ['HTTP_ORIGIN' => 'https://app.example.com']);
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());

        $this->browser->request('OPTIONS', '/mcp', server: ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
    }

    public function testEveryAnswerToAnAllowedOriginNamesIt(): void
    {
        $_SERVER['MCP_CORS_ALLOW_ORIGIN'] = 'https://app.example.com';
        $this->origin = 'https://app.example.com';

        $this->rpc('tools/list');
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame(self::CHALLENGE, $this->browser->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertGrantedTo('https://app.example.com');
        $this->assertSame('WWW-Authenticate', $this->browser->getResponse()->headers->get('Access-Control-Expose-Headers'));

        $result = $this->rpc('tools/call', self::READ_BOOK, 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertFalse($result['result']['isError'] ?? false);
        $this->assertGrantedTo('https://app.example.com');
        $this->assertSame('Mcp-Session-Id, WWW-Authenticate, Retry-After', $this->browser->getResponse()->headers->get('Access-Control-Expose-Headers'));

        $this->identityProviderDown = true;
        self::getContainer()->get('cache.app')->clear();
        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(503, $this->browser->getResponse()->getStatusCode());
        $this->assertGrantedTo('https://app.example.com');
    }

    public function testAWildcardGrantsAnyOriginWithoutReflectingIt(): void
    {
        $_SERVER['MCP_CORS_ALLOW_ORIGIN'] = '*';
        $this->origin = 'https://anything.example.org';

        $this->preflight();
        $this->assertSame(204, $this->browser->getResponse()->getStatusCode());
        $this->assertSame('*', $this->browser->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($this->browser->getResponse()->headers->has('Access-Control-Allow-Credentials'));

        $this->rpc('tools/list');
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame('*', $this->browser->getResponse()->headers->get('Access-Control-Allow-Origin'));

        $this->rpc('tools/list', authorization: 'Bearer ' . $this->token());
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertSame('*', $this->browser->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->assertFalse($this->browser->getResponse()->headers->has('Access-Control-Allow-Credentials'));
    }

    private function preflight(string $requestedHeaders = 'authorization, content-type'): void
    {
        $this->browser->request('OPTIONS', '/mcp', server: ['HTTP_ORIGIN' => $this->origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => $requestedHeaders]);
    }

    private function assertNoCorsGrant(): void
    {
        $headers = $this->browser->getResponse()->headers;
        $this->assertFalse($headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($headers->has('Access-Control-Allow-Credentials'));
        $this->assertFalse($headers->has('Access-Control-Max-Age'));
    }

    private function assertGrantedTo(string $origin): void
    {
        $response = $this->browser->getResponse();
        $this->assertSame($origin, $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(['Origin'], $response->getVary());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    private function assertNoUpstreamRequestCarries(string $inboundToken): void
    {
        $this->assertNotSame([], $this->upstreamRequests);
        $needles = [$inboundToken, ...array_filter(explode('.', $inboundToken), static fn (string $part): bool => \strlen($part) > 16)];

        foreach ($this->upstreamRequests as $request) {
            $haystack = $request['method'] . ' ' . $request['url'] . "\n" . implode("\n", $request['headers']) . "\n\n" . $request['body'];
            foreach ($needles as $needle) {
                $this->assertStringNotContainsString($needle, $haystack);
                $this->assertStringNotContainsString($needle, urldecode($haystack));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function upstreamAuthorizations(): array
    {
        return array_values(array_filter(
            array_merge(...array_column($this->upstreamRequests, 'headers')),
            static fn (string $line): bool => 1 === preg_match('/^(proxy-)?authorization:/i', $line),
        ));
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed>
     */
    private static function claims(array $claims = []): array
    {
        return $claims + ['iss' => self::ISSUER, 'sub' => 'alice', 'aud' => 'mcp-gateway', 'iat' => time() - 10, 'exp' => time() + 300];
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function token(array $claims = []): string
    {
        return TokenMint::rs256(self::$key, self::claims($claims));
    }

    private function tokenForTheUpstreamApi(): string
    {
        return $this->token(['aud' => 'api-platform']);
    }

    private function tokenWithoutAudience(): string
    {
        return TokenMint::rs256(self::$key, array_diff_key(self::claims(), ['aud' => true]));
    }

    private function tokenOfAnotherIssuer(): string
    {
        return $this->token(['iss' => 'https://evil.example.com/realms/demo']);
    }

    private function expiredToken(): string
    {
        return $this->token(['iat' => time() - 900, 'exp' => time() - 600]);
    }

    private function tokenNotValidYet(): string
    {
        return $this->token(['nbf' => time() + 600]);
    }

    private function unsignedToken(): string
    {
        return TokenMint::unsigned(self::$key, self::claims());
    }

    private function hmacToken(): string
    {
        return TokenMint::hs256WithPublicKey(self::$key, self::claims());
    }

    private function tokenOfAnotherKey(): string
    {
        return TokenMint::rs256(TokenMint::rsaKey('key-1'), self::claims());
    }

    private function opaqueToken(): string
    {
        return 'b3BhcXVlLXRva2Vu';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = [], ?string $authorization = null): array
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
        if (null !== $authorization) {
            $headers['HTTP_AUTHORIZATION'] = $authorization;
        }
        if (null !== $this->origin) {
            $headers['HTTP_ORIGIN'] = $this->origin;
        }
        if (null !== $this->host) {
            $headers['HTTP_HOST'] = $this->host;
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
            $this->upstreamRequests[] = ['method' => $method, 'url' => $url, 'headers' => $options['headers'], 'body' => \is_string($body) ? $body : json_encode($options['json'] ?? null)];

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
                        '@type' => 'PublishAction',
                        'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/1/publication', 'httpMethod' => 'POST'],
                    ]],
                ]), ['response_headers' => ['link' => ['<https://localhost/credential-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]]),
                'https://localhost/books/1/publication' => new MockResponse('{"status":"published"}'),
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
