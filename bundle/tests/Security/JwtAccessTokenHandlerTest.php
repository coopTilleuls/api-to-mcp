<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\AsymmetricSignatureAlgorithms;
use ApiToMcp\Security\JwtAccessTokenHandler;
use Jose\Component\Core\JWK;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\AuthenticationServiceException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class JwtAccessTokenHandlerTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.com/realms/demo';
    private const string DISCOVERY = 'https://idp.example.com/realms/demo/.well-known/openid-configuration';
    private const string JWKS_URI = 'https://idp.example.com/realms/demo/certs';
    private const int NOW = 1500;

    private static JWK $key;
    private static JWK $rotated;

    /** @var list<JWK> */
    private array $served;
    /** @var list<string> */
    private array $requested = [];
    /** @var array<string, mixed> */
    private array $discovery = ['issuer' => self::ISSUER, 'jwks_uri' => self::JWKS_URI];
    private ArrayAdapter $cache;
    /** @var array<string, \Closure(): MockResponse> */
    private array $answers = [];

    public static function setUpBeforeClass(): void
    {
        self::$key = TokenMint::rsaKey('key-1');
        self::$rotated = TokenMint::rsaKey('key-2');
    }

    protected function setUp(): void
    {
        $this->served = [self::$key];
        $this->cache = new ArrayAdapter();
    }

    public function testAValidTokenGivesTheSubjectAndTheClaims(): void
    {
        $badge = $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims(['aud' => ['mcp-gateway']])));

        $this->assertSame('alice', $badge->getUserIdentifier());
        $this->assertSame(['mcp-gateway'], $badge->getAttributes()['aud']);
        $this->assertSame([self::DISCOVERY, self::JWKS_URI], $this->requested);
    }

    public function testTheKeysAreFetchedOnce(): void
    {
        $handler = $this->handler();
        $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
        $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims(['sub' => 'bob'])));

        $this->assertSame([self::DISCOVERY, self::JWKS_URI], $this->requested);
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('refusedClaims')]
    public function testClaimsAreChecked(array $claims): void
    {
        $token = TokenMint::rs256(self::$key, array_filter($claims + self::claims(), static fn (mixed $value): bool => null !== $value));

        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom($token);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function refusedClaims(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://evil.example.com']];
        yield 'issuer with a trailing slash' => [['iss' => self::ISSUER . '/']];
        yield 'no issuer' => [['iss' => null]];
        yield 'expired' => [['exp' => self::NOW - 31]];
        yield 'no expiry' => [['exp' => null]];
        yield 'not valid yet' => [['nbf' => self::NOW + 31]];
        yield 'issued in the future' => [['iat' => self::NOW + 31]];
        yield 'no subject' => [['sub' => null]];
        yield 'empty subject' => [['sub' => '']];
        yield 'subject that is not a string' => [['sub' => ['alice']]];
    }

    /**
     * @param array<string, mixed> $claims
     */
    #[DataProvider('skewedClaims')]
    public function testASmallClockSkewIsTolerated(array $claims): void
    {
        $badge = $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, $claims + self::claims()));

        $this->assertSame('alice', $badge->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function skewedClaims(): iterable
    {
        yield 'just expired' => [['exp' => self::NOW - 20]];
        yield 'valid in a moment' => [['nbf' => self::NOW + 20, 'iat' => self::NOW + 20]];
    }

    public function testAnUnsignedTokenIsRefused(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom(TokenMint::unsigned(self::$key, self::claims()));
    }

    public function testAnHmacTokenKeyedWithThePublicKeyIsRefused(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom(TokenMint::hs256WithPublicKey(self::$key, self::claims()));
    }

    public function testAnAlgorithmOutsideTheAllowedListIsRefused(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler(algorithms: ['ES256'])->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
    }

    public function testATokenSignedByAKeyTheIssuerDoesNotPublishIsRefused(): void
    {
        $forged = TokenMint::rs256(TokenMint::rsaKey('key-1'), self::claims());

        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom($forged);
    }

    #[DataProvider('notATokens')]
    public function testGarbageIsRefusedNotA500(string $token): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom($token);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notATokens(): iterable
    {
        yield 'opaque' => ['opaque-token'];
        yield 'three empty parts' => ['..'];
        yield 'not base64' => ['a.b.c'];
    }

    public function testAPayloadThatIsNotAnObjectIsRefused(): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, ['alice']));
    }

    public function testARotatedKeyIsFetchedOnceWhenItsKidIsUnknown(): void
    {
        $handler = $this->handler();
        $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
        $this->served = [self::$rotated];

        $badge = $handler->getUserBadgeFrom(TokenMint::rs256(self::$rotated, self::claims(['sub' => 'bob'])));

        $this->assertSame('bob', $badge->getUserIdentifier());
        $this->assertSame([self::DISCOVERY, self::JWKS_URI, self::DISCOVERY, self::JWKS_URI], $this->requested);
    }

    public function testUnknownKidsDoNotTurnIntoAStreamOfFetches(): void
    {
        $handler = $this->handler();
        $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));

        foreach (['stranger-1', 'stranger-2', 'stranger-3'] as $kid) {
            try {
                $handler->getUserBadgeFrom(TokenMint::rs256(TokenMint::rsaKey($kid), self::claims()));
                $this->fail('A key the issuer does not publish must be refused.');
            } catch (BadCredentialsException) {
            }
        }

        $this->assertCount(4, $this->requested);
    }

    public function testKeyLocationsNamedByTheTokenAreNeverFetched(): void
    {
        $attacker = TokenMint::rsaKey('attacker');
        $token = TokenMint::rs256($attacker, self::claims(), [
            'jku' => 'https://evil.example.com/jwks.json',
            'x5u' => 'https://evil.example.com/cert.pem',
            'jwk' => $attacker->toPublic()->jsonSerialize(),
        ]);

        try {
            $this->handler()->getUserBadgeFrom($token);
            $this->fail('A token verified with its own key must be refused.');
        } catch (BadCredentialsException) {
        }

        $this->assertSame([], array_filter($this->requested, static fn (string $url): bool => str_contains($url, 'evil.example.com')));
    }

    public function testADiscoveryDocumentOfAnotherIssuerIsRefused(): void
    {
        $this->discovery['issuer'] = 'https://evil.example.com';

        try {
            $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
            $this->fail('Keys announced under another issuer must not be trusted.');
        } catch (BadCredentialsException) {
        }

        $this->assertSame([self::DISCOVERY], $this->requested);
    }

    public function testAKeySetOverPlainHttpIsRefusedForAnHttpsIssuer(): void
    {
        $this->discovery['jwks_uri'] = 'http://idp.example.com/realms/demo/certs';

        try {
            $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
            $this->fail('The key set must not be fetched over a weaker transport than the discovery document.');
        } catch (BadCredentialsException) {
        }

        $this->assertSame([self::DISCOVERY], $this->requested);
    }

    public function testTheKeysAreFoundThroughTheOAuthMetadataDocumentWhenThereIsNoOpenIdOne(): void
    {
        $location = 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo';
        $this->answers[self::DISCOVERY] = static fn (): MockResponse => new JsonMockResponse([], ['http_code' => 404]);
        $this->answers[$location] = fn (): MockResponse => new JsonMockResponse($this->discovery);

        $badge = $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));

        $this->assertSame('alice', $badge->getUserIdentifier());
        $this->assertSame([self::DISCOVERY, $location, self::JWKS_URI], $this->requested);
    }

    public function testAnOAuthMetadataDocumentOfAnotherIssuerIsRefused(): void
    {
        $this->answers[self::DISCOVERY] = static fn (): MockResponse => new JsonMockResponse([], ['http_code' => 404]);
        $this->answers['https://idp.example.com/.well-known/oauth-authorization-server/realms/demo'] = static fn (): MockResponse => new JsonMockResponse(['issuer' => 'https://evil.example.com', 'jwks_uri' => self::JWKS_URI]);

        try {
            $this->handler()->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));
            $this->fail('Keys announced under another issuer must not be trusted.');
        } catch (BadCredentialsException) {
        }

        $this->assertNotContains(self::JWKS_URI, $this->requested);
    }

    /**
     * @param \Closure(): MockResponse $answer
     */
    #[DataProvider('outages')]
    public function testAnIdentityProviderThatCannotBeReachedIsNotARefusedToken(string $url, \Closure $answer): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $message . json_encode($context)];
            }
        };
        $this->answers[$url] = $answer;
        $token = TokenMint::rs256(self::$key, self::claims());

        try {
            $this->handler(logger: $logger)->getUserBadgeFrom($token);
            $this->fail('The token cannot be validated.');
        } catch (AuthenticationServiceException $e) {
            $this->assertStringNotContainsString($token, $e->getMessage() . $e->getTraceAsString());
        }

        $this->assertSame(['error'], array_column($logger->records, 0));
        $this->assertStringNotContainsString($token, $logger->records[0][1]);
        $this->assertStringNotContainsString(explode('.', $token)[2], $logger->records[0][1]);
    }

    /**
     * @return iterable<string, array{string, \Closure(): MockResponse}>
     */
    public static function outages(): iterable
    {
        yield 'discovery unreachable' => [self::DISCOVERY, static fn (): MockResponse => new MockResponse('', ['error' => 'Connection refused'])];
        yield 'discovery 503' => [self::DISCOVERY, static fn (): MockResponse => new MockResponse('', ['http_code' => 503])];
        yield 'discovery that is not JSON' => [self::DISCOVERY, static fn (): MockResponse => new MockResponse('<html>')];
        yield 'no metadata document at all' => [self::DISCOVERY, static fn (): MockResponse => new MockResponse('', ['http_code' => 404])];
        yield 'keys unreachable' => [self::JWKS_URI, static fn (): MockResponse => new MockResponse('', ['error' => 'Timeout'])];
        yield 'keys 500' => [self::JWKS_URI, static fn (): MockResponse => new MockResponse('', ['http_code' => 500])];
    }

    public function testAnOutageDuringARefetchKeepsTheKnownKeys(): void
    {
        $handler = $this->handler();
        $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()));

        $this->answers[self::DISCOVERY] = static fn (): MockResponse => new MockResponse('', ['http_code' => 503]);
        try {
            $handler->getUserBadgeFrom(TokenMint::rs256(TokenMint::rsaKey('unknown'), self::claims()));
            $this->fail('An unknown key cannot be looked up during an outage.');
        } catch (AuthenticationServiceException) {
        }

        $this->assertSame('alice', $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims()))->getUserIdentifier());
        $this->assertSame([self::DISCOVERY, self::JWKS_URI, self::DISCOVERY, 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo'], $this->requested);
    }

    public function testRequiredClaimsMustMatchExactly(): void
    {
        $handler = $this->handler(requiredClaims: ['tokenType' => 'access-token']);

        $this->assertSame('alice', $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims(['tokenType' => 'access-token'])))->getUserIdentifier());

        foreach ([['tokenType' => 'id-token'], []] as $claims) {
            try {
                $handler->getUserBadgeFrom(TokenMint::rs256(self::$key, self::claims($claims)));
                $this->fail('A token without the required claim value must be refused.');
            } catch (BadCredentialsException) {
            }
        }
    }

    public function testARefusedTokenIsLoggedWithoutTheTokenAndBelowError(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, $message . json_encode($context)];
            }
        };
        $token = TokenMint::rs256(self::$key, self::claims(['exp' => 10]));

        try {
            $this->handler(logger: $logger)->getUserBadgeFrom($token);
            $this->fail('An expired token must be refused.');
        } catch (BadCredentialsException $e) {
            $this->assertStringNotContainsString($token, $e->getMessage() . $e->getTraceAsString());
        }

        $this->assertSame(['notice'], array_column($logger->records, 0));
        $this->assertStringNotContainsString($token, $logger->records[0][1]);
        $this->assertStringNotContainsString(explode('.', $token)[2], $logger->records[0][1]);
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @return array<string, mixed>
     */
    private static function claims(array $claims = []): array
    {
        return $claims + ['iss' => self::ISSUER, 'sub' => 'alice', 'aud' => 'mcp-gateway', 'iat' => 1000, 'exp' => 2000];
    }

    /**
     * @param list<string>         $algorithms
     * @param array<string, mixed> $requiredClaims
     */
    private function handler(array $algorithms = ['RS256'], array $requiredClaims = [], ?AbstractLogger $logger = null): JwtAccessTokenHandler
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requested[] = $url;
            $this->assertSame(0, $options['max_redirects']);
            if (isset($this->answers[$url])) {
                return $this->answers[$url]();
            }

            return match ($url) {
                self::DISCOVERY => new JsonMockResponse($this->discovery),
                self::JWKS_URI => new JsonMockResponse(['keys' => array_map(static fn (JWK $key): array => $key->toPublic()->jsonSerialize(), $this->served)]),
                default => new JsonMockResponse([], ['http_code' => 404]),
            };
        });

        return new JwtAccessTokenHandler(
            client: $client,
            cache: $this->cache,
            issuer: self::ISSUER,
            algorithms: AsymmetricSignatureAlgorithms::manager($algorithms),
            requiredClaims: $requiredClaims,
            logger: $logger,
            clock: new MockClock(new \DateTimeImmutable('@' . self::NOW)),
        );
    }
}
