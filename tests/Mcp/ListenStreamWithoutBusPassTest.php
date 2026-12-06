<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Mcp\ListenStreamWithoutBusPass;
use Mcp\Server\Builder;
use Mcp\Server\Subscription\InMemoryNotificationBus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

final class ListenStreamWithoutBusPassTest extends TestCase
{
    public function testWithoutANotificationBusTheStreamIsHeldForTheShortestLifetime(): void
    {
        $container = new ContainerBuilder();
        $builder = $container->register('mcp.server.default.builder', Builder::class);

        (new ListenStreamWithoutBusPass())->process($container);

        $lifetimes = array_column(array_filter($builder->getMethodCalls(), static fn (array $call): bool => 'setSubscriptionLifetime' === $call[0]), 1);
        $this->assertCount(1, $lifetimes);
        $this->assertGreaterThan(0.0, $lifetimes[0][0], 'The SDK holds a stream of lifetime 0 until the client leaves.');
        $now = microtime(true);
        $this->assertSame($now, $now + $lifetimes[0][0], 'The lifetime must be over by the time the stream first checks it.');
    }

    public function testWithANotificationBusTheConfiguredLifetimeIsLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $builder = $container->register('mcp.server.default.builder', Builder::class)
            ->addMethodCall('setNotificationBus', [new Definition(InMemoryNotificationBus::class)])
            ->addMethodCall('setSubscriptionLifetime', [30.0])
        ;

        (new ListenStreamWithoutBusPass())->process($container);

        $this->assertSame([
            ['setNotificationBus', [$builder->getMethodCalls()[0][1][0]]],
            ['setSubscriptionLifetime', [30.0]],
        ], $builder->getMethodCalls());
    }
}
