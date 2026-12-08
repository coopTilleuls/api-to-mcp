<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class LegacyDiscoveryModeAtBootTest extends KernelTestCase
{
    /** @var array{mixed, mixed} */
    private array $previous;

    protected function setUp(): void
    {
        $this->previous = [$_SERVER['MCP_LEGACY_DISCOVERY_MODE'] ?? null, $_ENV['MCP_LEGACY_DISCOVERY_MODE'] ?? null];
    }

    // .env sets the variable in $_ENV, which the container reads before $_SERVER.
    protected function tearDown(): void
    {
        [$server, $env] = $this->previous;
        unset($_SERVER['MCP_LEGACY_DISCOVERY_MODE'], $_ENV['MCP_LEGACY_DISCOVERY_MODE']);
        if (null !== $server) {
            $_SERVER['MCP_LEGACY_DISCOVERY_MODE'] = $server;
        }
        if (null !== $env) {
            $_ENV['MCP_LEGACY_DISCOVERY_MODE'] = $env;
        }
        parent::tearDown();
    }

    public function testAnUnknownModeStopsTheBoot(): void
    {
        $_SERVER['MCP_LEGACY_DISCOVERY_MODE'] = $_ENV['MCP_LEGACY_DISCOVERY_MODE'] = 'dinamic';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('api_to_mcp.mcp.legacy_discovery_mode must be one of');

        self::bootKernel();
    }
}
