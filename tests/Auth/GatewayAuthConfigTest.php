<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthMode;
use App\Auth\GatewayAuthConfig;
use App\Auth\InvalidAuthConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayAuthConfigTest extends TestCase
{
    private const array TABLE = ['gw-admin' => 'Bearer upstream-admin'];
    private const array OAUTH = ['mode' => 'oauth', 'issuer' => 'https://idp.example.com/realms/demo', 'resource' => 'https://gw.example.com/mcp'];

    public function testNothingConfiguredMeansNoAuthentication(): void
    {
        $this->assertSame(AuthMode::None, self::config()->mode);
    }

    public function testACredentialTableAloneMeansStatic(): void
    {
        $this->assertSame(AuthMode::Static, self::config(staticCredentials: self::TABLE)->mode);
        $this->assertSame(AuthMode::Static, self::config(mode: 'static', staticCredentials: self::TABLE)->mode);
    }

    public function testOAuthDefaults(): void
    {
        $config = self::config(...self::OAUTH);

        $this->assertSame(AuthMode::OAuth, $config->mode);
        $this->assertSame('https://idp.example.com/realms/demo', $config->issuer);
        $this->assertSame('https://gw.example.com/mcp', $config->resource()->uri);
        $this->assertSame(['https://gw.example.com/mcp'], $config->audiences);
        $this->assertSame(['RS256', 'ES256'], $config->algorithms);
        $this->assertSame([], $config->requiredClaims);
    }

    public function testOAuthAudiencesAlgorithmsAndRequiredClaimsAreConfigurable(): void
    {
        $config = self::config(...self::OAUTH, audiences: [' hydra-gateway ', '', 'account'], algorithms: ['PS256'], requiredClaims: ['tokenType' => 'access-token']);

        $this->assertSame(['hydra-gateway', 'account'], $config->audiences);
        $this->assertSame(['PS256'], $config->algorithms);
        $this->assertSame(['tokenType' => 'access-token'], $config->requiredClaims);
    }

    public function testTheResourceIsOnlyAvailableInOAuthMode(): void
    {
        $this->expectException(\LogicException::class);
        self::config()->resource();
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('inconsistent')]
    public function testAnInconsistentCombinationSaysWhatToSet(array $arguments, string $hint): void
    {
        try {
            self::config(...$arguments);
            $this->fail('The configuration must be refused.');
        } catch (InvalidAuthConfiguration $e) {
            $this->assertStringContainsString($hint, $e->getMessage());
            $this->assertStringNotContainsString('upstream-admin', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function inconsistent(): iterable
    {
        yield 'unknown mode' => [['mode' => 'jwt'], 'GATEWAY_AUTH must be one of none, static, oauth'];
        yield 'static without a table' => [['mode' => 'static'], 'set UPSTREAM_CREDENTIALS'];
        yield 'none with a table' => [['mode' => 'none', 'staticCredentials' => self::TABLE], 'set GATEWAY_AUTH=static'];
        yield 'oauth with a table' => [[...self::OAUTH, 'staticCredentials' => self::TABLE], 'empty UPSTREAM_CREDENTIALS'];
        yield 'oauth without an issuer' => [[...self::OAUTH, 'issuer' => ''], 'set OAUTH_ISSUER'];
        yield 'oauth without a resource' => [[...self::OAUTH, 'resource' => ''], 'set OAUTH_RESOURCE'];
        yield 'relative issuer' => [[...self::OAUTH, 'issuer' => 'idp.example.com'], 'OAUTH_ISSUER must be an absolute http(s) URL without a query or a fragment'];
        yield 'relative resource' => [[...self::OAUTH, 'resource' => '/mcp'], 'OAUTH_RESOURCE must be an absolute http(s) URI without a fragment or a query'];
        yield 'resource with a fragment' => [[...self::OAUTH, 'resource' => 'https://gw.example.com/mcp#x'], 'OAUTH_RESOURCE must be an absolute http(s) URI without a fragment or a query'];
        yield 'no algorithm' => [[...self::OAUTH, 'algorithms' => ['']], 'set OAUTH_JWT_ALGORITHMS'];
        yield 'unsigned tokens' => [[...self::OAUTH, 'algorithms' => ['RS256', 'none']], 'OAUTH_JWT_ALGORITHMS only accepts asymmetric algorithms'];
        yield 'shared secret' => [[...self::OAUTH, 'algorithms' => ['HS256']], 'OAUTH_JWT_ALGORITHMS only accepts asymmetric algorithms'];
        yield 'issuer without the mode' => [['issuer' => 'https://idp.example.com'], 'set GATEWAY_AUTH=oauth'];
        yield 'resource in static mode' => [['mode' => 'static', 'staticCredentials' => self::TABLE, 'resource' => 'https://gw.example.com/mcp'], 'set GATEWAY_AUTH=oauth'];
    }

    /**
     * @param array<string, string> $staticCredentials
     * @param list<string>          $audiences
     * @param list<string>          $algorithms
     * @param array<string, mixed>  $requiredClaims
     */
    private static function config(string $mode = '', array $staticCredentials = [], string $issuer = '', string $resource = '', array $audiences = [], array $algorithms = ['RS256', 'ES256'], array $requiredClaims = []): GatewayAuthConfig
    {
        return new GatewayAuthConfig($mode, $staticCredentials, $issuer, $resource, $audiences, $algorithms, $requiredClaims);
    }
}
