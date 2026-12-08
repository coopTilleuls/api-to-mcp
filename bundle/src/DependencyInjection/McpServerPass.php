<?php

declare(strict_types=1);

namespace ApiToMcp\DependencyInjection;

use ApiToMcp\Http\CorsPolicy;
use ApiToMcp\Mcp\AllowedHosts;
use ApiToMcp\Mcp\Groups\GroupsExtension;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

final class McpServerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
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
}
