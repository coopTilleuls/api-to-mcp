<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\UpstreamAuthorization;
use App\Http\UpstreamCredentials;

final readonly class ModeUpstreamAuthorization implements UpstreamAuthorization
{
    public function __construct(
        private GatewayAuthConfig $config,
        private UpstreamCredentials $staticTable,
        private WithoutUpstreamAuthorization $none,
        private TokenExchangeUpstreamAuthorization $exchange,
    ) {
    }

    public function forCurrentCaller(): ?string
    {
        return $this->current()->forCurrentCaller();
    }

    public function renew(#[\SensitiveParameter] string $refused): ?string
    {
        return $this->current()->renew($refused);
    }

    public function cacheScope(): string
    {
        return $this->current()->cacheScope();
    }

    private function current(): UpstreamAuthorization
    {
        return match ($this->config->upstream) {
            UpstreamAuthMode::Exchange => $this->exchange,
            UpstreamAuthMode::Static => $this->staticTable,
            UpstreamAuthMode::None => AuthMode::OAuth === $this->config->mode ? $this->none : $this->staticTable,
        };
    }
}
