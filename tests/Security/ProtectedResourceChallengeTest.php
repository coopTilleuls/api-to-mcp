<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\ProtectedResource;
use App\Security\ProtectedResourceChallenge;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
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

    private function challenge(): ProtectedResourceChallenge
    {
        return new ProtectedResourceChallenge(new ProtectedResource('https://gw.example.com/mcp'));
    }
}
