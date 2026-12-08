<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Security\AsymmetricSignatureAlgorithms;
use ApiToMcp\Security\AudienceTokenHandler;
use ApiToMcp\Security\JwtAccessTokenHandler;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OAuthTokenHandlerFactory
{
    public function __construct(
        private GatewayAuthConfig $config,
        #[Autowire(service: 'api_to_mcp.identity_provider.client')]
        private HttpClientInterface $identityProviderClient,
        private CacheInterface $cache,
        private LoggerInterface $logger,
        private ClockInterface $clock,
    ) {
    }

    public function create(): AccessTokenHandlerInterface
    {
        return new CallerTokenHandler(new AudienceTokenHandler(
            new JwtAccessTokenHandler(
                client: $this->identityProviderClient,
                cache: $this->cache,
                issuer: $this->config->issuer,
                algorithms: AsymmetricSignatureAlgorithms::manager($this->config->algorithms),
                requiredClaims: $this->config->requiredClaims,
                logger: $this->logger,
                clock: $this->clock,
            ),
            $this->config->audiences,
        ));
    }
}
