<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use ApiToMcp\Auth\AuthMode;
use ApiToMcp\Auth\GatewayAuthConfig;
use ApiToMcp\Auth\InvalidAuthConfiguration;
use ApiToMcp\Auth\UpstreamAuthMode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AuthConfigurationAtBootTest extends KernelTestCase
{
    private const array VARIABLES = ['GATEWAY_AUTH', 'UPSTREAM_CREDENTIALS', 'OAUTH_ISSUER', 'OAUTH_RESOURCE', 'OAUTH_AUDIENCE', 'UPSTREAM_AUTH', 'OAUTH_CLIENT_ID', 'OAUTH_CLIENT_SECRET', 'UPSTREAM_AUDIENCE', 'UPSTREAM_RESOURCE', 'UPSTREAM_SCOPE', 'OAUTH_TOKEN_ENDPOINT', 'OAUTH_INTROSPECTION_ENDPOINT'];

    protected function tearDown(): void
    {
        foreach (self::VARIABLES as $name) {
            unset($_SERVER[$name]);
        }
        parent::tearDown();
    }

    public function testAnInconsistentConfigurationStopsTheBoot(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';

        $this->expectException(InvalidAuthConfiguration::class);
        $this->expectExceptionMessage('set api_to_mcp.auth.oauth.issuer');

        self::bootKernel();
    }

    public function testNothingConfiguredBoots(): void
    {
        $this->assertSame(AuthMode::None, self::getContainer()->get(GatewayAuthConfig::class)->mode);
    }

    public function testOAuthSettingsComeFromTheEnvironment(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = 'https://idp.example.com/realms/demo';
        $_SERVER['OAUTH_RESOURCE'] = 'https://gw.example.com/mcp';
        $_SERVER['OAUTH_AUDIENCE'] = 'mcp-gateway,account';
        $_SERVER['UPSTREAM_AUTH'] = 'none';

        $config = self::getContainer()->get(GatewayAuthConfig::class);

        $this->assertSame(AuthMode::OAuth, $config->mode);
        $this->assertSame(['mcp-gateway', 'account'], $config->audiences);
        $this->assertSame(['RS256', 'ES256'], $config->algorithms);
    }

    public function testOAuthWithoutAnUpstreamModeStopsTheBoot(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = 'https://idp.example.com/realms/demo';
        $_SERVER['OAUTH_RESOURCE'] = 'https://gw.example.com/mcp';

        $this->expectException(InvalidAuthConfiguration::class);
        $this->expectExceptionMessage('api_to_mcp.auth.mode=oauth needs api_to_mcp.auth.upstream.mode');

        self::bootKernel();
    }

    public function testExchangeSettingsComeFromTheEnvironment(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = 'https://idp.example.com/realms/demo';
        $_SERVER['OAUTH_RESOURCE'] = 'https://gw.example.com/mcp';
        $_SERVER['UPSTREAM_AUTH'] = 'exchange';
        $_SERVER['OAUTH_CLIENT_ID'] = 'mcp-gateway';
        $_SERVER['OAUTH_CLIENT_SECRET'] = 's3cr3t-value';
        $_SERVER['UPSTREAM_AUDIENCE'] = 'api-platform';
        $_SERVER['UPSTREAM_SCOPE'] = 'books:read';
        $_SERVER['OAUTH_INTROSPECTION_ENDPOINT'] = 'https://idp.example.com/introspect';

        $config = self::getContainer()->get(GatewayAuthConfig::class);

        $this->assertSame(UpstreamAuthMode::Exchange, $config->upstream);
        $this->assertSame('mcp-gateway', $config->exchange()->clientId);
        $this->assertSame('api-platform', $config->exchange()->audience);
        $this->assertSame('books:read', $config->exchange()->scope);
        $this->assertNull($config->exchange()->tokenEndpoint);
        $this->assertSame('https://idp.example.com/introspect', $config->exchange()->introspectionEndpoint);
    }

    public function testAnExchangeWithoutItsSecretStopsTheBoot(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = 'https://idp.example.com/realms/demo';
        $_SERVER['OAUTH_RESOURCE'] = 'https://gw.example.com/mcp';
        $_SERVER['UPSTREAM_AUTH'] = 'exchange';
        $_SERVER['OAUTH_CLIENT_ID'] = 'mcp-gateway';
        $_SERVER['UPSTREAM_AUDIENCE'] = 'api-platform';

        $this->expectException(InvalidAuthConfiguration::class);
        $this->expectExceptionMessage('set api_to_mcp.auth.upstream.exchange.client_secret');

        self::bootKernel();
    }

    public function testAVariableSetAfterTheBootIsStillRead(): void
    {
        self::bootKernel();
        $_SERVER['UPSTREAM_CREDENTIALS'] = '{"gw-admin":"Bearer upstream-admin"}';

        $this->assertSame(AuthMode::Static, self::getContainer()->get(GatewayAuthConfig::class)->mode);
    }
}
