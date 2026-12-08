<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Auth;

use ApiToMcp\Auth\AuthMode;
use ApiToMcp\Auth\GatewayAuthConfig;
use ApiToMcp\Auth\InvalidAuthConfiguration;
use ApiToMcp\Auth\UpstreamAuthMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayAuthConfigTest extends TestCase
{
    private const array TABLE = ['gw-admin' => 'Bearer upstream-admin'];
    private const array OAUTH = ['mode' => 'oauth', 'issuer' => 'https://idp.example.com/realms/demo', 'resource' => 'https://gw.example.com/mcp', 'upstreamAuth' => 'none'];
    private const array EXCHANGE = [...self::OAUTH, 'upstreamAuth' => 'exchange', 'clientId' => 'mcp-gateway', 'clientSecret' => 's3cr3t-value', 'upstreamAudience' => 'api-platform'];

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
        $config = self::config(...self::OAUTH, audiences: [' mcp-gateway ', '', 'account'], algorithms: ['PS256'], requiredClaims: ['tokenType' => 'access-token']);

        $this->assertSame(['mcp-gateway', 'account'], $config->audiences);
        $this->assertSame(['PS256'], $config->algorithms);
        $this->assertSame(['tokenType' => 'access-token'], $config->requiredClaims);
    }

    public function testTheUpstreamModeFollowsTheGatewayModeOutsideOAuth(): void
    {
        $this->assertSame(UpstreamAuthMode::None, self::config()->upstream);
        $this->assertSame(UpstreamAuthMode::None, self::config(upstreamAuth: 'none')->upstream);
        $this->assertSame(UpstreamAuthMode::Static, self::config(staticCredentials: self::TABLE)->upstream);
        $this->assertSame(UpstreamAuthMode::None, self::config(...self::OAUTH)->upstream);
    }

    public function testExchangeSettings(): void
    {
        $config = self::config(...self::EXCHANGE);

        $this->assertSame(UpstreamAuthMode::Exchange, $config->upstream);
        $this->assertSame('mcp-gateway', $config->exchange()->clientId);
        $this->assertSame('s3cr3t-value', $config->exchange()->clientSecret);
        $this->assertSame('api-platform', $config->exchange()->audience);
        $this->assertNull($config->exchange()->resource);
        $this->assertNull($config->exchange()->scope);
        $this->assertNull($config->exchange()->tokenEndpoint);
        $this->assertNull($config->exchange()->introspectionEndpoint);
    }

    public function testExchangeTargetsAndEndpointAreConfigurable(): void
    {
        $settings = self::config(...['upstreamAudience' => '', 'upstreamResource' => 'https://api.example.com', 'upstreamScope' => ' books:read  books:write ', 'tokenEndpoint' => 'https://idp.example.com/token', 'introspectionEndpoint' => 'https://idp.example.com/introspect'] + self::EXCHANGE)->exchange();

        $this->assertNull($settings->audience);
        $this->assertSame('https://api.example.com', $settings->resource);
        $this->assertSame('books:read books:write', $settings->scope);
        $this->assertSame('https://idp.example.com/token', $settings->tokenEndpoint);
        $this->assertSame('https://idp.example.com/introspect', $settings->introspectionEndpoint);
    }

    public function testTheClientSecretIsNotDumped(): void
    {
        $config = self::config(...self::EXCHANGE);

        $this->assertStringNotContainsString('s3cr3t-value', print_r($config, true) . print_r($config->exchange(), true) . var_export($config->exchange()->__debugInfo(), true));
    }

    public function testThereAreNoExchangeSettingsWithoutTheExchange(): void
    {
        $this->expectException(\LogicException::class);
        self::config(...self::OAUTH)->exchange();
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
            $this->assertStringNotContainsString('s3cr3t-value', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function inconsistent(): iterable
    {
        yield 'unknown mode' => [['mode' => 'jwt'], 'api_to_mcp.auth.mode must be one of none, static, oauth'];
        yield 'static without a table' => [['mode' => 'static'], 'set api_to_mcp.auth.static_credentials'];
        yield 'none with a table' => [['mode' => 'none', 'staticCredentials' => self::TABLE], 'set api_to_mcp.auth.mode=static'];
        yield 'oauth with a table' => [[...self::OAUTH, 'staticCredentials' => self::TABLE], 'empty api_to_mcp.auth.static_credentials'];
        yield 'oauth without an issuer' => [[...self::OAUTH, 'issuer' => ''], 'set api_to_mcp.auth.oauth.issuer'];
        yield 'oauth without a resource' => [[...self::OAUTH, 'resource' => ''], 'set api_to_mcp.auth.oauth.resource'];
        yield 'relative issuer' => [[...self::OAUTH, 'issuer' => 'idp.example.com'], 'api_to_mcp.auth.oauth.issuer must be an absolute http(s) URL without a query or a fragment'];
        yield 'relative resource' => [[...self::OAUTH, 'resource' => '/mcp'], 'api_to_mcp.auth.oauth.resource must be an absolute http(s) URI without a fragment or a query'];
        yield 'resource with a fragment' => [[...self::OAUTH, 'resource' => 'https://gw.example.com/mcp#x'], 'api_to_mcp.auth.oauth.resource must be an absolute http(s) URI without a fragment or a query'];
        yield 'no algorithm' => [[...self::OAUTH, 'algorithms' => ['']], 'set api_to_mcp.auth.oauth.jwt_algorithms'];
        yield 'unsigned tokens' => [[...self::OAUTH, 'algorithms' => ['RS256', 'none']], 'api_to_mcp.auth.oauth.jwt_algorithms only accepts asymmetric algorithms'];
        yield 'shared secret' => [[...self::OAUTH, 'algorithms' => ['HS256']], 'api_to_mcp.auth.oauth.jwt_algorithms only accepts asymmetric algorithms'];
        yield 'issuer without the mode' => [['issuer' => 'https://idp.example.com'], 'set api_to_mcp.auth.mode=oauth'];
        yield 'oauth without an upstream mode' => [[...self::OAUTH, 'upstreamAuth' => ''], '"none" sends no credential upstream; "exchange" needs api_to_mcp.auth.upstream.exchange.client_id, api_to_mcp.auth.upstream.exchange.client_secret and api_to_mcp.auth.upstream.exchange.audience or api_to_mcp.auth.upstream.exchange.resource'];
        yield 'unknown upstream mode' => [[...self::OAUTH, 'upstreamAuth' => 'passthrough'], 'api_to_mcp.auth.upstream.mode must be one of none, exchange'];
        yield 'static upstream mode named' => [['staticCredentials' => self::TABLE, 'upstreamAuth' => 'static'], 'api_to_mcp.auth.upstream.mode must be one of none, exchange'];
        yield 'exchange without oauth' => [['upstreamAuth' => 'exchange', 'clientId' => 'mcp-gateway', 'clientSecret' => 's3cr3t-value', 'upstreamAudience' => 'api-platform'], 'set api_to_mcp.auth.mode=oauth'];
        yield 'exchange in static mode' => [['staticCredentials' => self::TABLE, 'upstreamAuth' => 'exchange', 'clientSecret' => 's3cr3t-value'], 'set api_to_mcp.auth.mode=oauth'];
        yield 'no upstream credential in static mode' => [['staticCredentials' => self::TABLE, 'upstreamAuth' => 'none'], 'remove api_to_mcp.auth.upstream.mode'];
        yield 'exchange without a client id' => [[...self::EXCHANGE, 'clientId' => ''], 'set api_to_mcp.auth.upstream.exchange.client_id'];
        yield 'exchange without a client secret' => [[...self::EXCHANGE, 'clientSecret' => ''], 'set api_to_mcp.auth.upstream.exchange.client_secret'];
        yield 'exchange without a target' => [[...self::EXCHANGE, 'upstreamAudience' => ''], 'set api_to_mcp.auth.upstream.exchange.audience'];
        yield 'relative upstream resource' => [[...self::EXCHANGE, 'upstreamResource' => '/api'], 'api_to_mcp.auth.upstream.exchange.resource must be an absolute URI without a fragment'];
        yield 'upstream resource with a fragment' => [[...self::EXCHANGE, 'upstreamResource' => 'https://api.example.com/#books'], 'api_to_mcp.auth.upstream.exchange.resource must be an absolute URI without a fragment'];
        yield 'relative token endpoint' => [[...self::EXCHANGE, 'tokenEndpoint' => '/token'], 'api_to_mcp.auth.upstream.exchange.token_endpoint must be an absolute http(s) URL'];
        yield 'token endpoint weaker than the issuer' => [[...self::EXCHANGE, 'tokenEndpoint' => 'http://idp.example.com/token'], 'api_to_mcp.auth.upstream.exchange.token_endpoint must use the "https" scheme'];
        yield 'relative introspection endpoint' => [[...self::EXCHANGE, 'introspectionEndpoint' => '/introspect'], 'api_to_mcp.auth.upstream.exchange.introspection_endpoint must be an absolute http(s) URL'];
        yield 'introspection endpoint weaker than the issuer' => [[...self::EXCHANGE, 'introspectionEndpoint' => 'http://idp.example.com/introspect'], 'api_to_mcp.auth.upstream.exchange.introspection_endpoint must use the "https" scheme'];
        yield 'introspection endpoint without the exchange' => [[...self::OAUTH, 'introspectionEndpoint' => 'https://idp.example.com/introspect'], 'api_to_mcp.auth.upstream.exchange.introspection_endpoint is set but no token exchange is configured'];
        yield 'exchange settings without the exchange' => [[...self::OAUTH, 'clientSecret' => 's3cr3t-value', 'upstreamAudience' => 'api-platform'], 'set api_to_mcp.auth.upstream.mode=exchange'];
        yield 'exchange settings without oauth' => [['upstreamAudience' => 'api-platform'], 'set api_to_mcp.auth.upstream.mode=exchange'];
        yield 'resource in static mode' => [['mode' => 'static', 'staticCredentials' => self::TABLE, 'resource' => 'https://gw.example.com/mcp'], 'set api_to_mcp.auth.mode=oauth'];
    }

    /**
     * @param array<string, string> $staticCredentials
     * @param list<string>          $audiences
     * @param list<string>          $algorithms
     * @param array<string, mixed>  $requiredClaims
     */
    private static function config(string $mode = '', array $staticCredentials = [], string $issuer = '', string $resource = '', array $audiences = [], array $algorithms = ['RS256', 'ES256'], array $requiredClaims = [], string $upstreamAuth = '', string $clientId = '', string $clientSecret = '', string $upstreamAudience = '', string $upstreamResource = '', string $upstreamScope = '', string $tokenEndpoint = '', string $introspectionEndpoint = ''): GatewayAuthConfig
    {
        return new GatewayAuthConfig($mode, $staticCredentials, $issuer, $resource, $audiences, $algorithms, $requiredClaims, $upstreamAuth, $clientId, $clientSecret, $upstreamAudience, $upstreamResource, $upstreamScope, $tokenEndpoint, $introspectionEndpoint);
    }
}
