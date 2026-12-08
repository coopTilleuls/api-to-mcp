<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Accepts a verified token only when its "aud" claim names one of the audiences this resource server answers to (RFC 8707 §2, RFC 9068 §4).
 * A list, because providers disagree on what they put there: the resource URI the client asked for, or a client id.
 */
final readonly class AudienceTokenHandler implements AccessTokenHandlerInterface
{
    /** @var array<string, true> */
    private array $accepted;

    /**
     * @param list<string> $audiences
     */
    public function __construct(private AccessTokenHandlerInterface $verifier, array $audiences)
    {
        if ([] === $audiences) {
            throw new \InvalidArgumentException('At least one accepted audience is required.');
        }

        $accepted = [];
        foreach ($audiences as $audience) {
            $accepted[$audience] = true;
        }

        $this->accepted = $accepted;
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $badge = $this->verifier->getUserBadgeFrom($accessToken);

        $audience = $badge->getAttributes()['aud'] ?? [];
        foreach (\is_array($audience) ? $audience : [$audience] as $name) {
            if (\is_string($name) && isset($this->accepted[$name])) {
                return $badge;
            }
        }

        throw new BadCredentialsException('The access token was not issued for this resource.');
    }
}
