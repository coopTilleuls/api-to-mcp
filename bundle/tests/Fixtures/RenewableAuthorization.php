<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Fixtures;

use ApiToMcp\Http\UpstreamAuthorization;

/**
 * Sends "Bearer old", and records every value the upstream refused.
 */
final class RenewableAuthorization implements UpstreamAuthorization
{
    /** @var list<string> */
    public array $refused = [];

    /**
     * @param array<string, string> $renewals refused value => the next one
     */
    public function __construct(private readonly array $renewals)
    {
    }

    public function forCurrentCaller(): string
    {
        return 'Bearer old';
    }

    public function renew(#[\SensitiveParameter] string $refused): ?string
    {
        $this->refused[] = $refused;

        return $this->renewals[$refused] ?? null;
    }

    public function cacheScope(): string
    {
        return '';
    }
}
