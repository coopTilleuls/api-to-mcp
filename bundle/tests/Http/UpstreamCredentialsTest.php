<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Http;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class UpstreamCredentialsTest extends TestCase
{
    private const string SECRET = 'kernel-secret';
    private const array MAP = ['gw-admin' => 'Bearer upstream-admin', 'gw-reader' => 'Bearer upstream-reader'];

    public function testIsDisabledByAnEmptyMap(): void
    {
        $this->assertFalse($this->credentials([], 'Bearer gw-admin')->enabled());
        $this->assertTrue($this->credentials(self::MAP)->enabled());
    }

    public function testCallerTokenIsTheBearerTokenOfTheRequest(): void
    {
        $this->assertSame('gw-admin', $this->credentials(self::MAP, 'Bearer gw-admin')->callerToken());
        $this->assertSame('gw-admin', $this->credentials(self::MAP, 'bearer gw-admin')->callerToken());
    }

    public function testCallerTokenIsNullWithoutAHeaderOrABearerScheme(): void
    {
        $this->assertNull($this->credentials(self::MAP)->callerToken());
        $this->assertNull($this->credentials(self::MAP, 'Basic Zm9vOmJhcg==')->callerToken());
        $this->assertNull(new UpstreamCredentials(self::MAP, new RequestStack(), new KeyedHash(self::SECRET))->callerToken());
    }

    public function testKnowsOnlyTheConfiguredTokens(): void
    {
        $credentials = $this->credentials(self::MAP);

        $this->assertTrue($credentials->knows('gw-reader'));
        $this->assertFalse($credentials->knows('gw-other'));
    }

    public function testCurrentCallerGetsTheMappedUpstreamValue(): void
    {
        $this->assertSame('Bearer upstream-reader', $this->credentials(self::MAP, 'Bearer gw-reader')->forCurrentCaller());
    }

    public function testAnonymousOrUnknownCallerGetsNothing(): void
    {
        $this->assertNull($this->credentials(self::MAP)->forCurrentCaller());
        $this->assertNull($this->credentials(self::MAP, 'Bearer gw-other')->forCurrentCaller());
        $this->assertNull($this->credentials([], 'Bearer gw-admin')->forCurrentCaller());
    }

    public function testCacheScopeIsEmptyForAnonymousAndDistinctPerUpstreamValue(): void
    {
        $this->assertSame('', $this->credentials(self::MAP)->cacheScope());

        $admin = $this->credentials(self::MAP, 'Bearer gw-admin')->cacheScope();
        $reader = $this->credentials(self::MAP, 'Bearer gw-reader')->cacheScope();

        $this->assertSame('.' . hash_hmac('sha256', 'Bearer upstream-admin', self::SECRET), $admin);
        $this->assertNotSame($admin, $reader);
        $this->assertStringNotContainsString('upstream-admin', $admin);
    }

    public function testOnlyTheMainRequestIsConsidered(): void
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer gw-admin']));
        $stack->push(Request::create('/sub'));

        $this->assertSame('gw-admin', new UpstreamCredentials(self::MAP, $stack, new KeyedHash(self::SECRET))->callerToken());
    }

    /**
     * @param array<string, string> $map
     */
    private function credentials(array $map, ?string $authorization = null): UpstreamCredentials
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/mcp', server: null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization]));

        return new UpstreamCredentials($map, $stack, new KeyedHash(self::SECRET));
    }
}
