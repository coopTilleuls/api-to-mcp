<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ProtectedResourceMetadataTest extends WebTestCase
{
    private const string ISSUER = 'https://idp.example.com/realms/demo';
    private const string RESOURCE = 'https://gw.example.com/mcp';

    protected function tearDown(): void
    {
        unset($_SERVER['GATEWAY_AUTH'], $_SERVER['OAUTH_ISSUER'], $_SERVER['OAUTH_RESOURCE'], $_SERVER['UPSTREAM_CREDENTIALS'], $_SERVER['UPSTREAM_AUTH']);
        parent::tearDown();
    }

    public function testTheRoutesAreNamedAfterTheBundle(): void
    {
        $routes = self::getContainer()->get('router')->getRouteCollection();

        $this->assertNotNull($routes->get('api_to_mcp_oauth_protected_resource_metadata_root'));
        $this->assertNotNull($routes->get('api_to_mcp_oauth_protected_resource_metadata'));
    }

    #[DataProvider('metadataPaths')]
    public function testOAuthModeServesTheMetadataDocument(string $path): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = self::ISSUER;
        $_SERVER['OAUTH_RESOURCE'] = self::RESOURCE;
        $_SERVER['UPSTREAM_AUTH'] = 'none';
        $browser = self::createClient();

        $browser->request('GET', $path);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        $this->assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        $this->assertSame(
            ['resource' => self::RESOURCE, 'authorization_servers' => [self::ISSUER], 'bearer_methods_supported' => ['header']],
            json_decode($browser->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
        $this->assertStringContainsString('"resource":"' . self::RESOURCE . '"', $browser->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function metadataPaths(): iterable
    {
        yield 'path inserted (RFC 9728 §3.1)' => ['/.well-known/oauth-protected-resource/mcp'];
        yield 'root' => ['/.well-known/oauth-protected-resource'];
    }

    public function testTheMetadataOfAnotherResourceIsNotFound(): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = self::ISSUER;
        $_SERVER['OAUTH_RESOURCE'] = self::RESOURCE;
        $_SERVER['UPSTREAM_AUTH'] = 'none';
        $browser = self::createClient();

        $browser->request('GET', '/.well-known/oauth-protected-resource/other');

        $this->assertResponseStatusCodeSame(404);
    }

    #[DataProvider('metadataPaths')]
    public function testThereIsNoMetadataDocumentOutsideOAuthMode(string $path): void
    {
        $_SERVER['UPSTREAM_CREDENTIALS'] = '{"gw-admin":"Bearer upstream-admin"}';
        $browser = self::createClient();

        $browser->request('GET', $path);

        $this->assertResponseStatusCodeSame(404);
    }

    #[DataProvider('authorizationServerPaths')]
    public function testTheGatewayIsNotAnAuthorizationServer(string $path): void
    {
        $_SERVER['GATEWAY_AUTH'] = 'oauth';
        $_SERVER['OAUTH_ISSUER'] = self::ISSUER;
        $_SERVER['OAUTH_RESOURCE'] = self::RESOURCE;
        $_SERVER['UPSTREAM_AUTH'] = 'none';
        $browser = self::createClient();

        $browser->request('GET', $path);

        $this->assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function authorizationServerPaths(): iterable
    {
        yield ['/.well-known/oauth-authorization-server'];
        yield ['/.well-known/oauth-authorization-server/mcp'];
        yield ['/.well-known/openid-configuration'];
        yield ['/.well-known/openid-configuration/mcp'];
        yield ['/mcp/.well-known/openid-configuration'];
        yield ['/authorize'];
        yield ['/token'];
        yield ['/register'];
    }
}
