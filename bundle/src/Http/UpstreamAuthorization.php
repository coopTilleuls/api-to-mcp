<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

interface UpstreamAuthorization
{
    /**
     * The Authorization header value sent upstream on behalf of the current caller, null to send none.
     */
    public function forCurrentCaller(): ?string;

    /**
     * Called when the upstream answered 401 to a value {@see self::forCurrentCaller()} gave: another value to send the request again with, once, or null when there is none.
     */
    public function renew(#[\SensitiveParameter] string $refused): ?string;

    /**
     * Suffix of the cache keys holding what the upstream answered to the current caller: two callers the upstream may answer differently never share one.
     */
    public function cacheScope(): string;
}
