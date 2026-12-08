<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the metadata an authorization server publishes about itself: the OpenID Connect discovery document, or the
 * RFC 8414 one when that document cannot be read: absent, moved or failing. A document is only used when it announces the issuer it was asked for (RFC 8414 §3.3).
 */
final readonly class AuthorizationServerMetadata
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ExceptionInterface        when no document could be fetched
     * @throws \UnexpectedValueException when the document is not the one of this issuer
     */
    public function fetch(string $issuer): array
    {
        try {
            $document = $this->client->request('GET', rtrim($issuer, '/') . '/.well-known/openid-configuration', ['max_redirects' => 0])->toArray();
        } catch (ClientExceptionInterface|RedirectionExceptionInterface|ServerExceptionInterface) {
            $document = $this->client->request('GET', self::oauthLocation($issuer), ['max_redirects' => 0])->toArray();
        }

        if ($issuer !== ($document['issuer'] ?? null)) {
            throw new \UnexpectedValueException('The metadata document of the authorization server announces another issuer than the configured one.');
        }

        return $document;
    }

    /**
     * An endpoint the document names, refused when it would send over plain HTTP what the issuer is trusted with over TLS.
     *
     * @throws ExceptionInterface        when no document could be fetched
     * @throws \UnexpectedValueException when the document, or the endpoint it names, cannot be used
     */
    public function endpoint(string $issuer, string $name): string
    {
        return $this->optionalEndpoint($issuer, $name) ?? throw new \UnexpectedValueException(\sprintf('The "%s" of the metadata document of the authorization server is not an absolute http(s) URL.', $name));
    }

    /**
     * An endpoint not every authorization server has: null when the document does not name it, the rules of {@see endpoint()} when it does.
     *
     * @throws ExceptionInterface        when no document could be fetched
     * @throws \UnexpectedValueException when the document, or the endpoint it names, cannot be used
     */
    public function optionalEndpoint(string $issuer, string $name): ?string
    {
        $url = $this->fetch($issuer)[$name] ?? null;
        if (null === $url) {
            return null;
        }

        if (!\is_string($url) || !\in_array($scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME)), ['http', 'https'], true) || !\is_string(parse_url($url, \PHP_URL_HOST))) {
            throw new \UnexpectedValueException(\sprintf('The "%s" of the metadata document of the authorization server is not an absolute http(s) URL.', $name));
        }
        if ('https' !== $scheme && str_starts_with(strtolower($issuer), 'https://')) {
            throw new \UnexpectedValueException(\sprintf('The "%s" of the metadata document of the authorization server must use the "https" scheme.', $name));
        }

        return $url;
    }

    /**
     * RFC 8414 §3.1: the well-known string goes between the host and the path of the issuer, where OpenID Connect appends it.
     */
    private static function oauthLocation(string $issuer): string
    {
        $path = (string) parse_url($issuer, \PHP_URL_PATH);
        $origin = '' === $path ? $issuer : substr($issuer, 0, -\strlen($path));

        return $origin . '/.well-known/oauth-authorization-server' . rtrim($path, '/');
    }
}
