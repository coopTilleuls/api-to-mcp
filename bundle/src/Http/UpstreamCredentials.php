<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class UpstreamCredentials implements UpstreamAuthorization
{
    /**
     * @param array<string, string> $credentials gateway bearer token => upstream Authorization header value
     */
    public function __construct(
        #[Autowire(env: 'json:UPSTREAM_CREDENTIALS')]
        private array $credentials,
        private RequestStack $requestStack,
    ) {
    }

    public function enabled(): bool
    {
        return [] !== $this->credentials;
    }

    public function callerToken(): ?string
    {
        $header = $this->requestStack->getMainRequest()?->headers->get('Authorization');
        if (null === $header || 1 !== preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            return null;
        }

        return $matches[1];
    }

    public function knows(string $token): bool
    {
        return isset($this->credentials[$token]);
    }

    public function forCurrentCaller(): ?string
    {
        $token = $this->callerToken();

        return null === $token ? null : ($this->credentials[$token] ?? null);
    }

    public function renew(#[\SensitiveParameter] string $refused): ?string
    {
        return null;
    }

    public function cacheScope(): string
    {
        $value = $this->forCurrentCaller();

        return null === $value ? '' : '.' . hash('xxh128', $value);
    }
}
