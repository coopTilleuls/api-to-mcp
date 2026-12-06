<?php

declare(strict_types=1);

namespace App\Mcp;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * mcp/sdk 0.9 holds a subscriptions/listen stream for its lifetime, 30 s, even when no notification bus can publish on it.
 * Fixed in mcp/sdk 0.10 (php-sdk#618, #705): remove this pass once symfony/mcp-bundle allows that version.
 */
final class ListenStreamWithoutBusPass implements CompilerPassInterface
{
    // A lifetime of 0 means "until the client leaves"; one below the clock's resolution is over when the stream first checks it.
    private const float SHORTEST_LIFETIME = \PHP_FLOAT_EPSILON;

    public function process(ContainerBuilder $container): void
    {
        $builder = $container->getDefinition('mcp.server.default.builder');

        if ($builder->hasMethodCall('setNotificationBus')) {
            return;
        }

        $builder->addMethodCall('setSubscriptionLifetime', [self::SHORTEST_LIFETIME]);
    }
}
