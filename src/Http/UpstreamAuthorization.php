<?php

declare(strict_types=1);

namespace App\Http;

interface UpstreamAuthorization
{
    /**
     * The Authorization header value sent upstream on behalf of the current caller, null to send none.
     */
    public function forCurrentCaller(): ?string;

    /**
     * Suffix of the cache keys holding what the upstream answered to the current caller: two callers the upstream may answer differently never share one.
     */
    public function cacheScope(): string;
}
