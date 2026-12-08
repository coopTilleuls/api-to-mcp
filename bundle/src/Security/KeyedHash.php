<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Credentials end up in cache keys: a plain hash of a guessable or leaked one would tell whose entry is whose.
 */
final readonly class KeyedHash
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        private string $secret,
    ) {
    }

    public function of(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $value, $this->secret);
    }
}
