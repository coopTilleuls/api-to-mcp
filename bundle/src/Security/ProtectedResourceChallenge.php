<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\AuthenticationServiceException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The Bearer challenge of a protected resource (RFC 6750 §3) carrying the location of its metadata (RFC 9728 §5.1):
 * without an error code when the request had no credentials, "invalid_token" when it had refused ones, "insufficient_scope" when they do not allow the request.
 */
final readonly class ProtectedResourceChallenge implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface, AccessDeniedHandlerInterface
{
    public function __construct(private ProtectedResource $resource)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->challenge(Response::HTTP_UNAUTHORIZED, '');
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        // The token could not be checked at all: a challenge would make the client authenticate again, and fail again.
        if ($exception instanceof AuthenticationServiceException) {
            return new Response(null, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->invalidToken();
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        return $this->challenge(Response::HTTP_FORBIDDEN, 'error="insufficient_scope", ');
    }

    public function invalidToken(): Response
    {
        return $this->challenge(Response::HTTP_UNAUTHORIZED, 'error="invalid_token", ');
    }

    private function challenge(int $status, string $error): Response
    {
        return new Response(null, $status, [
            'WWW-Authenticate' => \sprintf('Bearer %sresource_metadata="%s"', $error, $this->resource->metadataUrl()),
            // Without it a script in a browser cannot read the challenge of a cross-origin answer.
            'Access-Control-Expose-Headers' => 'WWW-Authenticate',
        ]);
    }
}
