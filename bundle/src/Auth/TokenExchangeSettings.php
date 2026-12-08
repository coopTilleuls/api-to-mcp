<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

final readonly class TokenExchangeSettings
{
    public function __construct(
        public string $clientId,
        #[\SensitiveParameter]
        public string $clientSecret,
        public ?string $audience,
        public ?string $resource,
        public ?string $scope,
        public ?string $tokenEndpoint,
        public ?string $introspectionEndpoint,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['clientSecret' => '***'] + get_object_vars($this);
    }
}
