<?php

declare(strict_types=1);

namespace ApiToMcp\Tests;

use ApiToMcp\ApiToMcpBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class ApiToMcpBundleTest extends TestCase
{
    public function testOnlyTheUpstreamBaseUrlIsRequired(): void
    {
        $config = self::process(['upstream' => ['base_url' => 'https://api.example.com']]);

        $this->assertSame('', $config['upstream']['accept']);
        $this->assertTrue($config['upstream']['tls_verify']);
        $this->assertSame('/mcp', $config['mcp']['path']);
        $this->assertSame('static', $config['mcp']['legacy_discovery_mode']);
        $this->assertSame([], $config['mcp']['allowed_hosts']);
        $this->assertSame(['RS256', 'ES256'], $config['auth']['oauth']['jwt_algorithms']);
        $this->assertSame('', $config['auth']['mode']);
        $this->assertStringContainsString('invoke_api_operation', $config['mcp']['instructions']['static']);
        $this->assertStringNotContainsString('invoke_api_operation', $config['mcp']['instructions']['dynamic']);
    }

    public function testWithoutTheUpstreamBaseUrlTheConfigurationIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        self::process(['upstream' => []]);
    }

    public function testAListIsNotAString(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('%env(csv:NAME)%');

        self::process(['upstream' => ['base_url' => 'https://api.example.com'], 'mcp' => ['allowed_hosts' => 'gateway.example.com']]);
    }

    public function testAnUnknownLegacyDiscoveryModeIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('dynamic, static, groups, flat');

        self::process(['upstream' => ['base_url' => 'https://api.example.com'], 'mcp' => ['legacy_discovery_mode' => 'dinamic']]);
    }

    public function testTheUpstreamClientIsPrepended(): void
    {
        $builder = self::prepended(['upstream' => ['base_url' => '%env(UPSTREAM_BASE_URL)%', 'tls_verify' => '%env(bool:UPSTREAM_TLS_VERIFY)%']]);

        $this->assertSame(
            ['base_uri' => '%env(UPSTREAM_BASE_URL)%', 'verify_peer' => '%env(bool:UPSTREAM_TLS_VERIFY)%', 'verify_host' => '%env(bool:UPSTREAM_TLS_VERIFY)%', 'max_redirects' => 0],
            $builder->getExtensionConfig('framework')[0]['http_client']['scoped_clients']['api_to_mcp.upstream_client'],
        );
    }

    public function testTheBundleServesItsOwnMcpServer(): void
    {
        $servers = self::prepended(['upstream' => ['base_url' => 'https://api.example.com']])->getExtensionConfig('mcp')[0]['servers'];

        $this->assertSame(['api_to_mcp'], array_keys($servers));
        $server = $servers['api_to_mcp'];
        $this->assertSame(['http' => true, 'stdio' => true], $server['transports']);
        $this->assertSame(['path' => '/mcp'], $server['http']);
        $this->assertSame(['tools' => ['*']], $server['registry']);
        $this->assertSame(['store' => 'file', 'directory' => '%kernel.cache_dir%/mcp/api_to_mcp', 'ttl' => 3600], $server['session']);
        $this->assertStringContainsString('invoke_api_operation', $server['instructions']);
    }

    public function testTheMcpServerTakesThePathTheSessionAndTheInstructionsOfTheConfiguration(): void
    {
        $server = self::prepended([
            'upstream' => ['base_url' => 'https://api.example.com'],
            'mcp' => ['path' => '/gateway', 'session' => ['directory' => '/var/lib/gateway', 'ttl' => 60], 'instructions' => ['static' => 'Read "/" first.']],
        ])->getExtensionConfig('mcp')[0]['servers']['api_to_mcp'];

        $this->assertSame(['path' => '/gateway'], $server['http']);
        $this->assertSame(['store' => 'file', 'directory' => '/var/lib/gateway', 'ttl' => 60], $server['session']);
        $this->assertSame('Read "/" first.', $server['instructions']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function prepended(array $config): ContainerBuilder
    {
        $builder = new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir()]));
        $builder->prependExtensionConfig('api_to_mcp', $config);

        $extension = new ApiToMcpBundle()->getContainerExtension();
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($builder);

        return $builder;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private static function process(array $config): array
    {
        $extension = new ApiToMcpBundle()->getContainerExtension();
        self::assertInstanceOf(ConfigurationExtensionInterface::class, $extension);
        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        self::assertInstanceOf(ConfigurationInterface::class, $configuration);

        return new Processor()->processConfiguration($configuration, [$config]);
    }
}
