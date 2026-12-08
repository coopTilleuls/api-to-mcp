<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

/**
 * An OAuth 2.0 protected resource identified by its resource URI (RFC 8707 §2), with the location of its metadata document (RFC 9728 §3.1).
 */
final readonly class ProtectedResource
{
    private const string WELL_KNOWN = '/.well-known/oauth-protected-resource';

    private string $origin;
    private string $host;
    private string $path;

    public function __construct(public string $uri)
    {
        $parts = parse_url($uri);
        if (false === $parts || !isset($parts['host']) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['fragment']) || isset($parts['query']) || str_contains($uri, '#') || str_contains($uri, '?')) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an absolute http(s) URI without a query or a fragment.', $uri));
        }

        $this->host = strtolower($parts['host']);
        $this->origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $this->path = rtrim($parts['path'] ?? '', '/');
    }

    public function host(): string
    {
        return $this->host;
    }

    public function metadataPath(): string
    {
        return self::WELL_KNOWN . $this->path;
    }

    public function metadataUrl(): string
    {
        return $this->origin . $this->metadataPath();
    }
}
