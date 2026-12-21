<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Turns a token the inner handlers accepted into the {@see AuthenticatedCaller} the rest of the gateway reads from the security token.
 */
final readonly class CallerTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(private AccessTokenHandlerInterface $verified)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $badge = $this->verified->getUserBadgeFrom($accessToken);
        $claims = $badge->getAttributes() ?? [];

        $issuer = $claims['iss'] ?? null;
        $expiry = $claims['exp'] ?? null;
        if (!\is_string($issuer) || !is_numeric($expiry)) {
            throw new BadCredentialsException('Invalid credentials.');
        }

        $scope = $claims['scope'] ?? [];
        $scopes = \is_string($scope) ? preg_split('/ +/', $scope, flags: \PREG_SPLIT_NO_EMPTY) : $scope;

        $granted = [];
        foreach (\is_array($scopes) ? $scopes : [] as $name) {
            if (\is_string($name)) {
                $granted[] = $name;
            }
        }

        $caller = new AuthenticatedCaller(
            $issuer,
            $badge->getUserIdentifier(),
            $accessToken,
            new \DateTimeImmutable('@' . (int) $expiry),
            $granted,
        );

        return new UserBadge($caller->subject, static fn (): AuthenticatedCaller => $caller, $claims);
    }
}
