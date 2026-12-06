<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\UpstreamAuthorization;

/**
 * oauth mode with no outbound leg: the upstream is called without any credential, never with the caller's token.
 * Caches are already split per caller, so a later outbound leg changes what is sent and nothing else.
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

    public function cacheScope(): string
    {
        $caller = $this->caller->get();

        return null === $caller ? '' : '.'.$caller->identityHash();
    }
}
