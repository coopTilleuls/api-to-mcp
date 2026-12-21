<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\AuthorizationServerMetadata;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

final class AuthorizationServerMetadataTest extends TestCase
{
    /** @var list<string> */
    private array $requested = [];

    public function testTheOpenIdDiscoveryDocumentIsReadFirst(): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $document = $this->metadata([$issuer . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => $issuer, 'token_endpoint' => $issuer . '/token'])])->fetch($issuer);

        $this->assertSame($issuer . '/token', $document['token_endpoint']);
        $this->assertSame([$issuer . '/.well-known/openid-configuration'], $this->requested);
    }

    /**
     * @param list<string> $locations
     */
    #[DataProvider('issuers')]
    public function testTheOAuthMetadataDocumentIsReadWhenThereIsNoOpenIdOne(string $issuer, array $locations): void
    {
        $document = $this->metadata([end($locations) => new JsonMockResponse(['issuer' => $issuer, 'jwks_uri' => 'https://idp.example.com/keys'])])->fetch($issuer);

        $this->assertSame('https://idp.example.com/keys', $document['jwks_uri']);
        $this->assertSame($locations, $this->requested);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function issuers(): iterable
    {
        yield 'issuer with a path: the well-known string is inserted before it (RFC 8414 §3.1)' => [
            'https://idp.example.com/realms/demo',
            ['https://idp.example.com/realms/demo/.well-known/openid-configuration', 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo'],
        ];
        yield 'issuer without a path' => [
            'https://idp.example.com:8443',
            ['https://idp.example.com:8443/.well-known/openid-configuration', 'https://idp.example.com:8443/.well-known/oauth-authorization-server'],
        ];
        yield 'terminating slash' => [
            'https://idp.example.com/tenant/',
            ['https://idp.example.com/tenant/.well-known/openid-configuration', 'https://idp.example.com/.well-known/oauth-authorization-server/tenant'],
        ];
    }

    #[DataProvider('locations')]
    public function testADocumentOfAnotherIssuerIsNotUsed(string $location): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('another issuer');

        $this->metadata([$location => new JsonMockResponse(['issuer' => 'https://evil.example.com', 'token_endpoint' => 'https://evil.example.com/token'])])->fetch('https://idp.example.com/realms/demo');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locations(): iterable
    {
        yield 'OpenID' => ['https://idp.example.com/realms/demo/.well-known/openid-configuration'];
        yield 'RFC 8414' => ['https://idp.example.com/.well-known/oauth-authorization-server/realms/demo'];
    }

    public function testNoDocumentAtAllIsAFailedFetch(): void
    {
        $this->expectException(ExceptionInterface::class);

        $this->metadata([])->fetch('https://idp.example.com/realms/demo');
    }

    #[DataProvider('unusableOpenIdAnswers')]
    public function testTheOAuthMetadataDocumentIsReadWhenTheOpenIdOneCannotBeUsed(MockResponse $answer): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $oauth = 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo';

        $document = $this->metadata([
            $issuer . '/.well-known/openid-configuration' => $answer,
            $oauth => new JsonMockResponse(['issuer' => $issuer, 'jwks_uri' => 'https://idp.example.com/keys']),
        ])->fetch($issuer);

        $this->assertSame('https://idp.example.com/keys', $document['jwks_uri']);
        $this->assertSame([$issuer . '/.well-known/openid-configuration', $oauth], $this->requested);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function unusableOpenIdAnswers(): iterable
    {
        yield 'redirection' => [new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://elsewhere.example.com/']])];
        yield 'server error' => [new MockResponse('', ['http_code' => 503])];
    }

    public function testAFailingServerOnBothLocationsIsAFailedFetch(): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $oauth = 'https://idp.example.com/.well-known/oauth-authorization-server/realms/demo';

        try {
            $this->metadata([$issuer . '/.well-known/openid-configuration' => new MockResponse('', ['http_code' => 503]), $oauth => new MockResponse('', ['http_code' => 503])])->fetch($issuer);
            $this->fail('The fetch must fail.');
        } catch (ExceptionInterface) {
        }

        $this->assertSame([$issuer . '/.well-known/openid-configuration', $oauth], $this->requested);
    }

    #[DataProvider('endpoints')]
    public function testAnEndpointIsAnAbsoluteUrlNoWeakerThanTheIssuer(string $endpoint, ?string $refusal): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $metadata = $this->metadata([$issuer . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => $issuer, 'token_endpoint' => $endpoint])]);

        if (null !== $refusal) {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage($refusal);
        }

        $this->assertSame($endpoint, $metadata->endpoint($issuer, 'token_endpoint'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function endpoints(): iterable
    {
        yield 'https' => ['https://idp.example.com/realms/demo/protocol/openid-connect/token', null];
        yield 'another host' => ['https://login.example.com/token', null];
        yield 'plain http for an https issuer' => ['http://idp.example.com/token', 'must use the "https" scheme'];
        yield 'relative' => ['/token', 'not an absolute http(s) URL'];
        yield 'another scheme' => ['file:///etc/passwd', 'not an absolute http(s) URL'];
    }

    public function testAMissingEndpointIsRefused(): void
    {
        $issuer = 'http://localhost:8080/realms/demo';
        $metadata = $this->metadata([$issuer . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => $issuer, 'jwks_uri' => 'http://localhost:8080/keys'])]);

        $this->assertSame('http://localhost:8080/keys', $metadata->endpoint($issuer, 'jwks_uri'));

        $this->expectException(\UnexpectedValueException::class);
        $metadata->endpoint($issuer, 'token_endpoint');
    }

    public function testAnEndpointTheServerDoesNotHaveIsNotAnError(): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $metadata = $this->metadata([$issuer . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => $issuer, 'introspection_endpoint' => 'https://idp.example.com/introspect', 'revocation_endpoint' => null])]);

        $this->assertSame('https://idp.example.com/introspect', $metadata->optionalEndpoint($issuer, 'introspection_endpoint'));
        $this->assertNull($metadata->optionalEndpoint($issuer, 'revocation_endpoint'));
        $this->assertNull($metadata->optionalEndpoint($issuer, 'device_authorization_endpoint'));
    }

    #[DataProvider('endpoints')]
    public function testAnEndpointTheServerMayNotHaveIsHeldToTheSameRulesWhenItDoes(string $endpoint, ?string $refusal): void
    {
        $issuer = 'https://idp.example.com/realms/demo';
        $metadata = $this->metadata([$issuer . '/.well-known/openid-configuration' => new JsonMockResponse(['issuer' => $issuer, 'introspection_endpoint' => $endpoint])]);

        if (null !== $refusal) {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage($refusal);
        }

        $this->assertSame($endpoint, $metadata->optionalEndpoint($issuer, 'introspection_endpoint'));
    }

    /**
     * @param array<string, MockResponse> $documents
     */
    private function metadata(array $documents): AuthorizationServerMetadata
    {
        return new AuthorizationServerMetadata(new MockHttpClient(function (string $method, string $url, array $options) use ($documents): MockResponse {
            $this->requested[] = $url;
            $this->assertSame('GET', $method);
            $this->assertSame(0, $options['max_redirects']);

            return $documents[$url] ?? new JsonMockResponse([], ['http_code' => 404]);
        }));
    }
}
