<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

final readonly class IssuedToken
{
    /**
     * @param ?int $expiresIn seconds of validity counted from the answer of the authorization server, null when it did not say
     */
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        public ?int $expiresIn = null,
        public ?string $scope = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['accessToken' => '***', 'expiresIn' => $this->expiresIn, 'scope' => $this->scope];
    }
}
