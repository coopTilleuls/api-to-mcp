<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

/**
 * Where an exchanged token is meant to be used (RFC 8693 §2.1): authorization servers read "audience", "resource", or both.
 */
final readonly class TokenExchangeTarget
{
    public function __construct(
        public ?string $audience = null,
        public ?string $resource = null,
        public ?string $scope = null,
    ) {
    }
}
