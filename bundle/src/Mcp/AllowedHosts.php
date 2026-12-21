<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

use ApiToMcp\Auth\AuthMode;
use ApiToMcp\Auth\GatewayAuthConfig;

/**
 * The Host headers the MCP transport accepts (DNS rebinding protection): the loopback names, mcp.allowed_hosts and, in oauth mode, the host of auth.oauth.resource.
 */
final readonly class AllowedHosts
{
    private const array LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    /** @var list<string> */
    private array $hosts;

    /**
     * @param list<?string> $allowed
     */
    public function __construct(
        array $allowed,
        GatewayAuthConfig $auth,
    ) {
        $hosts = self::LOOPBACK;
        $seen = array_fill_keys(self::LOOPBACK, true);
        foreach ($allowed as $entry) {
            if ('' === $entry = strtolower(trim($entry ?? ''))) {
                continue;
            }
            if (!preg_match('/^(?:[a-z0-9_]+(?:-+[a-z0-9_]+)*)(?:\.[a-z0-9_]+(?:-+[a-z0-9_]+)*)*$|^\[[0-9a-f:.]+\]$/', $entry)) {
                throw new \InvalidArgumentException(\sprintf('api_to_mcp.mcp.allowed_hosts lists host names only, without scheme, port or path (gateway.example.com); "%s" given.', $entry));
            }
            if (!isset($seen[$entry])) {
                $seen[$entry] = true;
                $hosts[] = $entry;
            }
        }
        if (AuthMode::OAuth === $auth->mode && !isset($seen[$host = $auth->resource()->host()])) {
            $hosts[] = $host;
        }

        $this->hosts = $hosts;
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        return $this->hosts;
    }
}
