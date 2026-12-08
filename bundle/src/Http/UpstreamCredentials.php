<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use ApiToMcp\Security\KeyedHash;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class UpstreamCredentials implements UpstreamAuthorization
{
    /**
     * @param array<string, string> $credentials gateway bearer token => upstream Authorization header value
     */
    public function __construct(
        private array $credentials,
        private RequestStack $requestStack,
        private KeyedHash $hash,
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

        return null === $value ? '' : '.' . $this->hash->of($value);
    }
}
