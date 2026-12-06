<?php

declare(strict_types=1);

namespace App\Auth;

use App\Security\AuthorizationServerMetadata;
use App\Security\CachedTokenExchange;
use App\Security\TokenExchangeClient;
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
        #[Autowire(service: 'oauth.identity_provider.client')]
        private HttpClientInterface $identityProviderClient,
        #[Autowire(service: 'cache.upstream_tokens')]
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
                $settings->tokenEndpoint ?? fn (): string => $this->cache->get('oauth_token_endpoint.'.hash('xxh128', $issuer), function (ItemInterface $item) use ($issuer): string {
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
}
