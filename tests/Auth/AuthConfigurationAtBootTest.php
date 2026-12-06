<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use App\Auth\AuthMode;
use App\Auth\GatewayAuthConfig;
use App\Auth\InvalidAuthConfiguration;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AuthConfigurationAtBootTest extends KernelTestCase
{
    private const array VARIABLES = ['GATEWAY_AUTH', 'UPSTREAM_CREDENTIALS', 'OAUTH_ISSUER', 'OAUTH_RESOURCE', 'OAUTH_AUDIENCE'];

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
        $this->expectExceptionMessage('set OAUTH_ISSUER');

        self::bootKernel();
    }

    public function testNothingConfiguredBoots(): void
    {
        $this->assertSame(AuthMode::None, static::getContainer()->get(GatewayAuthConfig::class)->mode);
    }

    public function testOAuthSettingsComeFromTheEnvironment(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = 'https://idp.example.com/realms/demo';
        $_SERVER['OAUTH_RESOURCE'] = 'https://gw.example.com/mcp';
        $_SERVER['OAUTH_AUDIENCE'] = 'hydra-gateway,account';

        $config = static::getContainer()->get(GatewayAuthConfig::class);

        $this->assertSame(AuthMode::OAuth, $config->mode);
        $this->assertSame(['hydra-gateway', 'account'], $config->audiences);
        $this->assertSame(['RS256', 'ES256'], $config->algorithms);
    }

    public function testAVariableSetAfterTheBootIsStillRead(): void
    {
        self::bootKernel();
        $_SERVER['UPSTREAM_CREDENTIALS'] = '{"gw-admin":"Bearer upstream-admin"}';

        $this->assertSame(AuthMode::Static, static::getContainer()->get(GatewayAuthConfig::class)->mode);
    }
}
