<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

enum DiscoveryMode: string
{
    /** Typed tools registered per session as resources are read, announced with list_changed. */
    case Dynamic = 'dynamic';

    /** A fixed tool list: reads describe the available operations, a second tool invokes them by URI. */
    case Static = 'static';

    /** read_api_resource alone in tools/list, the typed tools of each class served as groups (io.modelcontextprotocol/groups). */
    case Groups = 'groups';

    /** Control condition: read_api_resource plus every typed tool of every group, all listed up front. */
    case Flat = 'flat';

    public static function fromSetting(string $setting): self
    {
        return self::tryFrom($setting) ?? throw new \InvalidArgumentException(\sprintf('api_to_mcp.mcp.legacy_discovery_mode must be one of %s; "%s" given.', implode(', ', self::values()), $setting));
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
