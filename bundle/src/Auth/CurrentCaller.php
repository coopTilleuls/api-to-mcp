<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class CurrentCaller
{
    public function __construct(private TokenStorageInterface $tokens)
    {
    }

    public function get(): ?AuthenticatedCaller
    {
        $user = $this->tokens->getToken()?->getUser();

        return $user instanceof AuthenticatedCaller ? $user : null;
    }
}
