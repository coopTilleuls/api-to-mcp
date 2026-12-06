<?php

declare(strict_types=1);

use Mcp\Schema\ServerCapabilities;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

// Bench only, mounted by bench/compose.bus.yaml. The gateway has no MCP resource, so the SDK would agree to no resource subscription:
// the capability is declared by hand, which is what a real resource template over the API's URIs would bring.
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    // 25 s, not the default 30: max_execution_time is 30 s and counts wall time under FrankenPHP, a stream of 30 s dies on it instead of ending with its result.
    $container->extension('mcp', ['servers' => ['default' => ['subscriptions' => ['bus' => 'cache', 'lifetime' => 25.0]]]]);

    $builder->addCompilerPass(new class implements CompilerPassInterface {
        public function process(ContainerBuilder $container): void
        {
            $container->getDefinition('mcp.server.default.builder')->addMethodCall('setCapabilities', [
                new Definition(ServerCapabilities::class, ['$tools' => true, '$resources' => true, '$resourcesSubscribe' => true, '$prompts' => false, '$logging' => true, '$completions' => true]),
            ]);
        }
    });
};
