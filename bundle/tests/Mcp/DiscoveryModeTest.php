<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Mcp\DiscoveryMode;
use PHPUnit\Framework\TestCase;

final class DiscoveryModeTest extends TestCase
{
    public function testASettingNamesAMode(): void
    {
        $this->assertSame(DiscoveryMode::Groups, DiscoveryMode::fromSetting('groups'));
    }

    public function testAnUnknownSettingNamesTheSettingAndTheModes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('api_to_mcp.mcp.legacy_discovery_mode must be one of dynamic, static, groups, flat; "dinamic" given.');

        DiscoveryMode::fromSetting('dinamic');
    }
}
