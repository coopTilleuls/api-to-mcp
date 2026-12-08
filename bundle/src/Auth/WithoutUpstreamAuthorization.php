<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Http\UpstreamAuthorization;

/**
 * oauth mode with api_to_mcp.auth.upstream.mode=none: the upstream is called without any credential, never with the caller's token.
 */
final readonly class WithoutUpstreamAuthorization implements UpstreamAuthorization
{
    public function __construct(private CurrentCaller $caller)
    {
    }

    public function forCurrentCaller(): ?string
    {
        return null;
    }

    public function renew(#[\SensitiveParameter] string $refused): ?string
    {
        return null;
    }

    public function cacheScope(): string
    {
        $caller = $this->caller->get();

        return null === $caller ? '' : '.' . $caller->identityHash();
    }
}
