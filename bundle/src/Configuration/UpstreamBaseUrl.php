<?php

declare(strict_types=1);

namespace ApiToMcp\Configuration;

final readonly class UpstreamBaseUrl
{
    public function __construct(
        string $url,
    ) {
        if ('' === $url) {
            throw new UpstreamBaseUrlInvalid('api_to_mcp.upstream.base_url is not set: set it to the base URL of the API the gateway serves, e.g. https://api.example.com.');
        }

        $parts = parse_url($url);
        if (!\is_array($parts) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || '' === ($parts['host'] ?? '')) {
            throw new UpstreamBaseUrlInvalid(\sprintf('api_to_mcp.upstream.base_url must be an absolute http or https URL, got "%s".', $url));
        }
    }
}
