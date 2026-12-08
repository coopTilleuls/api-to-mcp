<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\DependencyInjection;

use ApiToMcp\DependencyInjection\McpServerPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;

final class McpServerPassTest extends TestCase
{
    public function testTheServerIsServedOnTheConfiguredPath(): void
    {
        $container = self::container('/mcp');

        new McpServerPass()->process($container);

        $this->assertCount(1, $container->getDefinition('mcp.server.api_to_mcp.builder')->getMethodCalls());
    }

    public function testAnotherPathSetInTheMcpConfigurationIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('set api_to_mcp.mcp.path');

        new McpServerPass()->process(self::container('/elsewhere'));
    }

    private static function container(string $servedPath): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('.api_to_mcp.mcp.path', '/mcp');
        $container->register('mcp.server.api_to_mcp.builder');
        $container->register('mcp.server.api_to_mcp.middleware_factory')->setArguments([null, []]);
        $container->register('mcp.server.route_loader')->setArguments([[
            ['name' => 'other', 'path' => '/mcp/other', 'controller' => 'mcp.server.other.controller::handle'],
            ['name' => 'api_to_mcp', 'path' => $servedPath, 'controller' => 'mcp.server.api_to_mcp.controller::handle'],
        ]]);

        return $container;
    }
}
