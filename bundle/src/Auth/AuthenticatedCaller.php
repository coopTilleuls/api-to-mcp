<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use Symfony\Component\Security\Core\User\UserInterface;

final readonly class AuthenticatedCaller implements UserInterface
{
    /**
     * @param non-empty-string $subject
     * @param string           $token   the access token as received: only ever presented back to its issuer, never sent upstream
     * @param list<string>     $scopes
     */
    public function __construct(
        public string $issuer,
        public string $subject,
        #[\SensitiveParameter]
        public string $token,
        public \DateTimeImmutable $expiresAt,
        public array $scopes = [],
    ) {
    }

    public function getRoles(): array
    {
        return [];
    }

    public function getUserIdentifier(): string
    {
        return $this->subject;
    }

    /**
     * Required by UserInterface of Symfony 7.4, gone in 8.0: the token is never erased, it is exchanged later in the request.
     */
    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    /**
     * Two tokens of one subject at one issuer are the same caller.
     */
    public function identityHash(): string
    {
        return hash('xxh128', $this->issuer . "\0" . $this->subject);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['issuer' => $this->issuer, 'subject' => $this->subject, 'token' => '***', 'expiresAt' => $this->expiresAt, 'scopes' => $this->scopes];
    }
}
