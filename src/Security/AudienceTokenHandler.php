<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Accepts a verified token only when its "aud" claim names one of the audiences this resource server answers to (RFC 8707 §2, RFC 9068 §4).
 * A list, because providers disagree on what they put there: the resource URI the client asked for, or a client id.
 */
final readonly class AudienceTokenHandler implements AccessTokenHandlerInterface
{
    /**
     * @param non-empty-list<string> $audiences
     */
    public function __construct(private AccessTokenHandlerInterface $verifier, private array $audiences)
    {
        if ([] === $audiences) {
            throw new \InvalidArgumentException('At least one accepted audience is required.');
        }
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $badge = $this->verifier->getUserBadgeFrom($accessToken);

        $audience = $badge->getAttributes()['aud'] ?? [];
        $audience = array_filter(\is_array($audience) ? $audience : [$audience], \is_string(...));

        if ([] === array_intersect($audience, $this->audiences)) {
            throw new BadCredentialsException('The access token was not issued for this resource.');
        }

        return $badge;
    }
}
