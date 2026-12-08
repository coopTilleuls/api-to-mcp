<?php

declare(strict_types=1);

namespace ApiToMcp\Configuration;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class UpstreamBaseUrl
{
    public function __construct(
        #[Autowire(env: 'UPSTREAM_BASE_URL')]
        string $url,
    ) {
        if ('' === $url) {
            throw new UpstreamBaseUrlInvalid('UPSTREAM_BASE_URL is not set: set it to the base URL of the API the gateway serves, e.g. https://api.example.com.');
        }

        $parts = parse_url($url);
        if (!\is_array($parts) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || '' === ($parts['host'] ?? '')) {
            throw new UpstreamBaseUrlInvalid(\sprintf('UPSTREAM_BASE_URL must be an absolute http or https URL, got "%s".', $url));
        }
    }
}
