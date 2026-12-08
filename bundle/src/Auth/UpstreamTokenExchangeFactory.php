<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Security\AuthorizationServerMetadata;
use ApiToMcp\Security\CachedTokenExchange;
use ApiToMcp\Security\TokenExchangeClient;
use ApiToMcp\Security\TokenIntrospectionClient;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class UpstreamTokenExchangeFactory
{
    private const int ENDPOINT_TTL = 3600;

    public function __construct(
        private GatewayAuthConfig $config,
        #[Autowire(service: 'api_to_mcp.identity_provider.client')]
        private HttpClientInterface $identityProviderClient,
        #[Autowire(service: 'api_to_mcp.cache.upstream_tokens')]
        private CacheItemPoolInterface $tokens,
        private CacheInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    public function create(): CachedTokenExchange
    {
        $settings = $this->config->exchange();
        $issuer = $this->config->issuer;

        return new CachedTokenExchange(
            new TokenExchangeClient(
                $this->identityProviderClient,
                $settings->tokenEndpoint ?? fn (): string => $this->cache->get('oauth_token_endpoint.' . hash('xxh128', $issuer), function (ItemInterface $item) use ($issuer): string {
                    $item->expiresAfter(self::ENDPOINT_TTL);

                    return new AuthorizationServerMetadata($this->identityProviderClient)->endpoint($issuer, 'token_endpoint');
                }),
                $settings->clientId,
                $settings->clientSecret,
            ),
            $this->tokens,
            $issuer,
            $this->clock,
        );
    }

    public function createIntrospection(): TokenIntrospectionClient
    {
        $settings = $this->config->exchange();
        $issuer = $this->config->issuer;

        return new TokenIntrospectionClient(
            $this->identityProviderClient,
            $settings->introspectionEndpoint ?? function () use ($issuer): string {
                // An authorization server without the endpoint is remembered as well, as an empty string: it is asked on a failure path.
                $endpoint = $this->cache->get('oauth_introspection_endpoint.' . hash('xxh128', $issuer), function (ItemInterface $item) use ($issuer): string {
                    $item->expiresAfter(self::ENDPOINT_TTL);

                    return new AuthorizationServerMetadata($this->identityProviderClient)->optionalEndpoint($issuer, 'introspection_endpoint') ?? '';
                });

                return '' !== $endpoint ? $endpoint : throw new \UnexpectedValueException('The metadata document of the authorization server names no "introspection_endpoint".');
            },
            $settings->clientId,
            $settings->clientSecret,
        );
    }
}
