<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The Bearer challenge of a protected resource (RFC 6750 §3) carrying the location of its metadata (RFC 9728 §5.1):
 * without an error code when the request had no credentials, "invalid_token" when it had refused ones.
 */
final readonly class ProtectedResourceChallenge implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(private ProtectedResource $resource)
    {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->unauthorized('');
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->unauthorized('error="invalid_token", ');
    }

    private function unauthorized(string $error): Response
    {
        return new Response(null, Response::HTTP_UNAUTHORIZED, [
            'WWW-Authenticate' => \sprintf('Bearer %sresource_metadata="%s"', $error, $this->resource->metadataUrl()),
        ]);
    }
}
