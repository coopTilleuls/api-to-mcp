<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Auth;

use ApiToMcp\Auth\AuthenticatedCaller;
use ApiToMcp\Auth\CurrentCaller;
use ApiToMcp\Auth\GatewayAuthConfig;
use ApiToMcp\Auth\TokenExchangeUpstreamAuthorization;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class TokenExchangeUpstreamAuthorizationTest extends TestCase
{
    private const string SECRET = 'kernel-secret';

    public function testTheCacheScopeIsAKeyedHashOfTheTokenAndNotOfTheIdentity(): void
    {
        $narrow = $this->authorization('token-with-read-scope')->cacheScope();
        $wide = $this->authorization('token-with-write-scope')->cacheScope();

        $this->assertSame('.' . hash_hmac('sha256', 'token-with-read-scope', self::SECRET), $narrow);
        $this->assertNotSame($narrow, $wide, 'Two tokens of one subject may carry different rights.');
    }

    public function testAnAnonymousCallerHasNoScope(): void
    {
        $this->assertSame('', $this->authorization(null)->cacheScope());
    }

    private function authorization(?string $token): TokenExchangeUpstreamAuthorization
    {
        $storage = new TokenStorage();
        if (null !== $token) {
            $storage->setToken(new UsernamePasswordToken(new AuthenticatedCaller('https://issuer.example', 'alice', $token, new \DateTimeImmutable('+1 hour')), 'main'));
        }

        return new TokenExchangeUpstreamAuthorization(
            new CurrentCaller($storage),
            new GatewayAuthConfig('none', [], '', '', [], [], []),
            static fn () => throw new \LogicException('No exchange expected.'),
            static fn () => throw new \LogicException('No introspection expected.'),
            new RequestStack(),
            new NullLogger(),
            new KeyedHash(self::SECRET),
        );
    }
}
