<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\ProtectedResource;
use ApiToMcp\Security\ProtectedResourceChallenge;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationServiceException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class ProtectedResourceChallengeTest extends TestCase
{
    public function testARequestWithoutCredentialsIsPointedAtTheMetadataWithoutAnErrorCode(): void
    {
        $response = $this->challenge()->start(Request::create('http://other-host.test/mcp'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Bearer resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"', $response->headers->get('WWW-Authenticate'));
    }

    public function testARefusedTokenIsAnInvalidToken(): void
    {
        $response = $this->challenge()->onAuthenticationFailure(Request::create('http://other-host.test/mcp'), new BadCredentialsException('secret detail'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Bearer error="invalid_token", resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"', $response->headers->get('WWW-Authenticate'));
        $this->assertStringNotContainsString('secret detail', (string) $response);
    }

    public function testAnAuthenticationThatCouldNotBeCarriedOutIsNotAChallenge(): void
    {
        $response = $this->challenge()->onAuthenticationFailure(Request::create('http://other-host.test/mcp'), new AuthenticationServiceException('secret detail'));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
        $this->assertStringNotContainsString('secret detail', (string) $response);
    }

    public function testADeniedAccessIsAnInsufficientScope(): void
    {
        $response = $this->challenge()->handle(Request::create('http://other-host.test/mcp'), new AccessDeniedException('secret detail'));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('Bearer error="insufficient_scope", resource_metadata="https://gw.example.com/.well-known/oauth-protected-resource/mcp"', $response->headers->get('WWW-Authenticate'));
        $this->assertSame('WWW-Authenticate', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertStringNotContainsString('secret detail', (string) $response);
    }

    public function testAScriptInABrowserMayReadTheChallenge(): void
    {
        $request = Request::create('http://other-host.test/mcp');

        $this->assertSame('WWW-Authenticate', $this->challenge()->start($request)->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('WWW-Authenticate', $this->challenge()->onAuthenticationFailure($request, new BadCredentialsException())->headers->get('Access-Control-Expose-Headers'));
        $this->assertSame('WWW-Authenticate', $this->challenge()->invalidToken()->headers->get('Access-Control-Expose-Headers'));
    }

    private function challenge(): ProtectedResourceChallenge
    {
        return new ProtectedResourceChallenge(new ProtectedResource('https://gw.example.com/mcp'));
    }
}
