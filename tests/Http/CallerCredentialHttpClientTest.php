<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\CallerCredentialHttpClient;
use App\Http\UpstreamCredentials;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class CallerCredentialHttpClientTest extends TestCase
{
    private const array MAP = ['gw-admin' => 'Bearer upstream-admin'];

    public function testAddsTheCredentialOfAKnownCaller(): void
    {
        $sent = [];
        $this->client($sent, 'Bearer gw-admin')->request('GET', '/books');

        $this->assertSame(['Authorization: Bearer upstream-admin'], $sent[0]);
    }

    public function testSendsNothingForAnAnonymousCaller(): void
    {
        $sent = [];
        $this->client($sent, null)->request('GET', '/books');

        $this->assertSame([], $sent[0]);
    }

    public function testSendsNothingForAnUnknownCaller(): void
    {
        $sent = [];
        $this->client($sent, 'Bearer gw-other')->request('GET', '/books');

        $this->assertSame([], $sent[0]);
    }

    public function testKeepsAnAuthorizationTheRequestAlreadyCarries(): void
    {
        $sent = [];
        $this->client($sent, 'Bearer gw-admin')->request('GET', '/books', ['headers' => ['authorization' => 'Bearer explicit']]);

        $this->assertSame(['authorization: Bearer explicit'], $sent[0]);
    }

    public function testKeepsTheOtherHeaders(): void
    {
        $sent = [];
        $this->client($sent, 'Bearer gw-admin')->request('GET', '/books', ['headers' => ['Accept' => 'application/json']]);

        $this->assertContains('Accept: application/json', $sent[0]);
        $this->assertContains('Authorization: Bearer upstream-admin', $sent[0]);
    }

    /**
     * @param list<list<string>> $sent
     */
    private function client(array &$sent, ?string $authorization): CallerCredentialHttpClient
    {
        $stack = new RequestStack();
        $stack->push(Request::create('/mcp', server: null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization]));

        return new CallerCredentialHttpClient(
            new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
                $sent[] = array_values(array_filter($options['headers'], static fn (string $line): bool => 1 === preg_match('/^(authorization|accept: application)/i', $line)));

                return new MockResponse('{}');
            }, 'https://localhost'),
            new UpstreamCredentials(self::MAP, $stack),
        );
    }
}
