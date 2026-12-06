<?php

declare(strict_types=1);

namespace App;

use App\Http\CorsPolicy;
use App\Mcp\AllowedHosts;
use App\Mcp\EmptyObjectSchemaValidator;
use App\Mcp\Groups\GroupsExtension;
use App\Mcp\ListenStreamWithoutBusPass;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public function boot(): void
    {
        $booted = $this->booted;
        parent::boot();

        if ($booted || !$this->container instanceof Container) {
            return;
        }

        $this->container->get('app.auth_config.boot_check');
        $this->container->get('app.allowed_hosts.boot_check');
        // The check must not freeze the variables it read: services resolve them when they are first built.
        $this->container->resetEnvCache();
    }

    public function process(ContainerBuilder $container): void
    {
        (new ListenStreamWithoutBusPass())->process($container);

        $container->getDefinition('mcp.server.default.builder')
            ->addMethodCall('enableExtension', [new Definition(GroupsExtension::class)])
        ;

        // The transport refuses a foreign Host (DNS rebinding protection) unless it is localhost, MCP_ALLOWED_HOSTS or the host of OAUTH_RESOURCE.
        $container->getDefinition('mcp.server.default.middleware_factory')
            ->replaceArgument(0, (new Definition('array'))->setFactory([new Reference(AllowedHosts::class), 'hosts']))
        ;

        // The transport refuses a foreign Origin (DNS rebinding protection) unless it is one a browser may call from.
        $container->getDefinition('mcp.server.default.middleware_factory')
            ->replaceArgument(1, (new Definition('array'))->setFactory([new Reference(CorsPolicy::class), 'origins']))
        ;

        $container->getDefinition('api_platform.mcp.handler')
            ->setArgument('$schemaValidator', new Reference(EmptyObjectSchemaValidator::class))
        ;
    }
}
