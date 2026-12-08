<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\CachedTokenExchange;
use ApiToMcp\Security\TokenExchangeClient;
use ApiToMcp\Security\TokenExchangeTarget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

final class CachedTokenExchangeTest extends TestCase
{
    private const int NOW = 10_000;

    private MockClock $clock;
    private ArrayAdapter $pool;
    /** @var list<array<string, string>> */
    private array $exchanges = [];
    private ?int $expiresIn = 300;

    protected function setUp(): void
    {
        $this->clock = new MockClock(new \DateTimeImmutable('@' . self::NOW));
        $this->pool = new ArrayAdapter();
    }

    public function testNothingIsCachedBeforeTheFirstExchange(): void
    {
        $this->assertNull($this->exchange()->cached('alice-token-1', self::target()));
        $this->assertSame([], $this->exchanges);
    }

    public function testWithinItsLifetimeATokenIsNotAskedAgain(): void
    {
        $exchange = $this->exchange();
        $issued = $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->clock->sleep(269);

        $this->assertSame($issued->accessToken, $exchange->cached('alice-token-1', self::target())?->accessToken);
        $this->assertCount(1, $this->exchanges);
    }

    public function testATokenIsDroppedThirtySecondsBeforeItExpires(): void
    {
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->clock->sleep(270);

        $this->assertNull($exchange->cached('alice-token-1', self::target()));
    }

    public function testATokenDoesNotOutliveTheSubjectTokenItWasIssuedFor(): void
    {
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', new \DateTimeImmutable('@' . (self::NOW + 100)), self::target());

        $this->clock->sleep(69);
        $this->assertNotNull($exchange->cached('alice-token-1', self::target()));

        $this->clock->sleep(1);
        $this->assertNull($exchange->cached('alice-token-1', self::target()));
    }

    public function testATokenWithoutALifetimeIsKeptUntilTheResetAndNeverInThePool(): void
    {
        $this->expiresIn = null;
        $exchange = $this->exchange();

        $issued = $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->assertSame('exchanged-1', $issued->accessToken);
        $this->assertSame([], array_filter($this->pool->getValues()));
        $this->assertSame('exchanged-1', $exchange->cached('alice-token-1', self::target())?->accessToken);
        $this->assertNull($exchange->cached('alice-token-1', self::target())->expiresIn);
        $this->assertNull($exchange->cached('alice-token-2', self::target()));
        $this->assertNull($exchange->cached('alice-token-1', new TokenExchangeTarget(audience: 'other-api')));

        $exchange->reset();

        $this->assertNull($exchange->cached('alice-token-1', self::target()));
        $this->assertCount(1, $this->exchanges);
    }

    public function testAForgottenTokenWithoutALifetimeIsAskedAgain(): void
    {
        $this->expiresIn = null;
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $exchange->forget('alice-token-1', self::target());

        $this->assertNull($exchange->cached('alice-token-1', self::target()));
    }

    public function testTheResetLeavesThePoolAlone(): void
    {
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $exchange->reset();

        $this->assertSame('exchanged-1', $exchange->cached('alice-token-1', self::target())?->accessToken);
    }

    public function testTheTokensKeptUntilTheResetAreNotDumped(): void
    {
        $this->expiresIn = null;
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->assertStringNotContainsString('exchanged-1', print_r($exchange, true));
    }

    public function testATokenThatWouldLiveLessThanTheMarginIsNotCached(): void
    {
        $this->expiresIn = 30;
        $exchange = $this->exchange();

        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->assertNull($exchange->cached('alice-token-1', self::target()));
        $this->assertSame([], array_filter($this->pool->getValues()));
    }

    public function testTwoTokensOfOneSubjectAreTwoEntries(): void
    {
        $exchange = $this->exchange();
        $first = $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->assertNull($exchange->cached('alice-token-2', self::target()));
        $second = $exchange->issue('alice-token-2', self::inAnHour(), self::target());

        $this->assertNotSame($first->accessToken, $second->accessToken);
        $this->assertSame($first->accessToken, $exchange->cached('alice-token-1', self::target())?->accessToken);
        $this->assertSame($second->accessToken, $exchange->cached('alice-token-2', self::target())?->accessToken);
        $this->assertSame(['alice-token-1', 'alice-token-2'], array_column($this->exchanges, 'subject_token'));
    }

    public function testAnotherTargetOrIssuerIsAnotherEntry(): void
    {
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $this->assertNull($exchange->cached('alice-token-1', new TokenExchangeTarget(audience: 'other-api')));
        $this->assertNull($exchange->cached('alice-token-1', new TokenExchangeTarget(audience: 'api-platform', resource: 'https://api.example.com')));
        $this->assertNull($exchange->cached('alice-token-1', new TokenExchangeTarget(audience: 'api-platform', scope: 'books:write')));
        $this->assertNull($this->exchange('https://other-idp.example.com')->cached('alice-token-1', self::target()));
    }

    public function testTheTargetIsSentToTheTokenEndpoint(): void
    {
        $this->exchange()->issue('alice-token-1', self::inAnHour(), new TokenExchangeTarget('api-platform', 'https://api.example.com', 'books:read'));

        $this->assertSame('api-platform', $this->exchanges[0]['audience']);
        $this->assertSame('https://api.example.com', $this->exchanges[0]['resource']);
        $this->assertSame('books:read', $this->exchanges[0]['scope']);
    }

    public function testAForgottenTokenIsAskedAgain(): void
    {
        $exchange = $this->exchange();
        $exchange->issue('alice-token-1', self::inAnHour(), self::target());

        $exchange->forget('alice-token-1', self::target());

        $this->assertNull($exchange->cached('alice-token-1', self::target()));
    }

    public function testNeitherTokenIsReadableInTheKeys(): void
    {
        $this->exchange()->issue('alice-token-1', self::inAnHour(), self::target());

        $keys = implode(' ', array_keys(array_filter($this->pool->getValues())));
        $this->assertNotSame('', $keys);
        $this->assertStringNotContainsString('alice-token-1', $keys);
        $this->assertStringNotContainsString('exchanged-1', $keys);
    }

    private static function target(): TokenExchangeTarget
    {
        return new TokenExchangeTarget(audience: 'api-platform');
    }

    private static function inAnHour(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . (self::NOW + 3600));
    }

    private function exchange(string $issuer = 'https://idp.example.com/realms/demo'): CachedTokenExchange
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            parse_str($options['body'], $form);
            $this->exchanges[] = $form;

            return new JsonMockResponse(array_filter(['access_token' => 'exchanged-' . \count($this->exchanges), 'token_type' => 'Bearer', 'expires_in' => $this->expiresIn]));
        });

        return new CachedTokenExchange(new TokenExchangeClient($http, 'https://idp.example.com/token', 'mcp-gateway', 's3cr3t'), $this->pool, $issuer, $this->clock);
    }
}
