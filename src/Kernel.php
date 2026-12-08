<?php

declare(strict_types=1);

namespace App;

use ApiToMcp\Http\CorsPolicy;
use ApiToMcp\Mcp\AllowedHosts;
use ApiToMcp\Mcp\Groups\GroupsExtension;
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

        $this->container->get('app.renamed_variables.boot_check');
        if ($this->checksUpstreamAtBoot()) {
            $this->container->get('app.upstream_base_url.boot_check');
        }
        $this->container->get('app.auth_config.boot_check');
        $this->container->get('app.allowed_hosts.boot_check');
        // The check must not freeze the variables it read: services resolve them when they are first built.
        $this->container->resetEnvCache();
    }

    // The CLI is exempt: the production image runs cache:clear, which boots the kernel, before any variable is set.
    protected function checksUpstreamAtBoot(): bool
    {
        return \PHP_SAPI !== 'cli';
    }

    public function process(ContainerBuilder $container): void
    {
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
    }
}
