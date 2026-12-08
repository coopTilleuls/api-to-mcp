<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\AudienceTokenHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

final class AudienceTokenHandlerTest extends TestCase
{
    private const array ACCEPTED = ['https://gw.example.com/mcp', 'mcp-gateway'];

    #[DataProvider('accepted')]
    public function testATokenIssuedForOneOfTheAcceptedAudiencesPasses(mixed $audience): void
    {
        $this->assertSame('alice', $this->handler($audience)->getUserBadgeFrom('token')->getUserIdentifier());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function accepted(): iterable
    {
        yield 'string' => ['mcp-gateway'];
        yield 'list' => [['account', 'https://gw.example.com/mcp']];
    }

    #[DataProvider('refused')]
    public function testATokenIssuedForSomethingElseIsRefused(mixed $audience): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler($audience)->getUserBadgeFrom('token');
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refused(): iterable
    {
        yield 'the upstream API' => ['api-platform'];
        yield 'a list without us' => [['api-platform', 'account']];
        yield 'none' => [null];
        yield 'empty list' => [[]];
        yield 'prefix of ours' => ['mcp'];
        yield 'not a string' => [[['mcp-gateway']]];
        yield 'other case' => ['Mcp-Gateway'];
    }

    public function testAnEmptyAcceptedListIsAConfigurationError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AudienceTokenHandler($this->createStub(AccessTokenHandlerInterface::class), []);
    }

    private function handler(mixed $audience): AudienceTokenHandler
    {
        $verifier = $this->createStub(AccessTokenHandlerInterface::class);
        $verifier->method('getUserBadgeFrom')->willReturn(new UserBadge('alice', null, null === $audience ? ['sub' => 'alice'] : ['sub' => 'alice', 'aud' => $audience]));

        return new AudienceTokenHandler($verifier, self::ACCEPTED);
    }
}
