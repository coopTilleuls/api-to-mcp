<?php

declare(strict_types=1);

namespace ApiToMcp\DependencyInjection;

use ApiToMcp\ApiToMcpBundle;
use ApiToMcp\Http\CorsPolicy;
use ApiToMcp\Mcp\AllowedHosts;
use ApiToMcp\Mcp\Groups\GroupsExtension;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

final class McpServerPass implements CompilerPassInterface
{
    public const string PATH_PARAMETER = '.api_to_mcp.mcp.path';

    public function process(ContainerBuilder $container): void
    {
        $this->assertServedOnTheConfiguredPath($container);

        $container->getDefinition('mcp.server.api_to_mcp.builder')
            ->addMethodCall('enableExtension', [new Definition(GroupsExtension::class)])
        ;

        // The transport refuses a foreign Host (DNS rebinding protection) unless it is localhost, mcp.allowed_hosts or the host of auth.oauth.resource.
        $container->getDefinition('mcp.server.api_to_mcp.middleware_factory')
            ->replaceArgument(0, new Definition('array')->setFactory([new Reference(AllowedHosts::class), 'hosts']))
        ;

        // The transport refuses a foreign Origin (DNS rebinding protection) unless it is one a browser may call from.
        $container->getDefinition('mcp.server.api_to_mcp.middleware_factory')
            ->replaceArgument(1, new Definition('array')->setFactory([new Reference(CorsPolicy::class), 'origins']))
        ;
    }

    /**
     * The oauth firewall, the CORS policy and the gateway token check match api_to_mcp.mcp.path: an endpoint served
     * elsewhere would answer without any of them.
     */
    private function assertServedOnTheConfiguredPath(ContainerBuilder $container): void
    {
        $configured = $container->getParameter(self::PATH_PARAMETER);

        foreach ($container->getDefinition('mcp.server.route_loader')->getArgument(0) as $route) {
            if (ApiToMcpBundle::SERVER === $route['name'] && $configured !== $route['path']) {
                throw new LogicException(\sprintf('The MCP server "%s" is served on "%s" but api_to_mcp.mcp.path is "%s": set api_to_mcp.mcp.path instead of mcp.servers.%1$s.http.path.', ApiToMcpBundle::SERVER, $route['path'], $configured));
            }
        }
    }
}
