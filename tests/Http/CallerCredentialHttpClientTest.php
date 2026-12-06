<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\CallerCredentialHttpClient;
use App\Http\UpstreamAuthorization;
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

    public function testARefusedCredentialIsRenewedAndTheRequestSentAgainOnce(): void
    {
        $sent = [];
        $authorization = $this->renewable(['Bearer old' => 'Bearer new', 'Bearer new' => 'Bearer newer']);
        $client = new CallerCredentialHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = [$method, $url, $options['body'] ?? '', ...array_values(array_filter($options['headers'], static fn (string $line): bool => str_starts_with($line, 'Authorization:')))];

            return \in_array('Authorization: Bearer new', $options['headers'], true) ? new MockResponse('{"ok":true}') : new MockResponse('refused', ['http_code' => 401]);
        }, 'https://localhost'), $authorization);

        $response = $client->request('POST', '/books', ['body' => '{"title":"x"}']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true], $response->toArray());
        $this->assertSame([
            ['POST', 'https://localhost/books', '{"title":"x"}', 'Authorization: Bearer old'],
            ['POST', 'https://localhost/books', '{"title":"x"}', 'Authorization: Bearer new'],
        ], $sent);
        $this->assertSame(['Bearer old'], $authorization->refused);
    }

    public function testASecondRefusalIsTheAnswer(): void
    {
        $sent = 0;
        $authorization = $this->renewable(['Bearer old' => 'Bearer new', 'Bearer new' => 'Bearer newer']);
        $client = new CallerCredentialHttpClient(new MockHttpClient(static function () use (&$sent): MockResponse {
            ++$sent;

            return new MockResponse('refused', ['http_code' => 401]);
        }, 'https://localhost'), $authorization);

        $response = $client->request('GET', '/books');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('refused', $response->getContent(false));
        $this->assertSame(2, $sent);
        $this->assertSame(['Bearer old'], $authorization->refused);
    }

    public function testARefusalWithoutAnotherCredentialIsTheAnswer(): void
    {
        $sent = 0;
        $authorization = $this->renewable([]);
        $client = new CallerCredentialHttpClient(new MockHttpClient(static function () use (&$sent): MockResponse {
            ++$sent;

            return new MockResponse('refused', ['http_code' => 401]);
        }, 'https://localhost'), $authorization);

        $response = $client->request('GET', '/books');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('refused', $response->getContent(false));
        $this->assertSame(1, $sent);
    }

    public function testAnotherStatusIsNotARefusedCredential(): void
    {
        $authorization = $this->renewable(['Bearer old' => 'Bearer new']);
        $client = new CallerCredentialHttpClient(new MockHttpClient(new MockResponse('forbidden', ['http_code' => 403]), 'https://localhost'), $authorization);

        $this->assertSame(403, $client->request('GET', '/books')->getStatusCode());
        $this->assertSame([], $authorization->refused);
    }

    public function testAnAuthorizationOfTheRequestIsNotRenewed(): void
    {
        $authorization = $this->renewable(['Bearer old' => 'Bearer new']);
        $client = new CallerCredentialHttpClient(new MockHttpClient(new MockResponse('refused', ['http_code' => 401]), 'https://localhost'), $authorization);

        $this->assertSame(401, $client->request('GET', '/books', ['headers' => ['Authorization' => 'Bearer explicit']])->getStatusCode());
        $this->assertSame([], $authorization->refused);
    }

    /**
     * @param array<string, string> $renewals refused value => the next one
     */
    private function renewable(array $renewals): UpstreamAuthorization
    {
        return new class($renewals) implements UpstreamAuthorization {
            /** @var list<string> */
            public array $refused = [];

            /**
             * @param array<string, string> $renewals
             */
            public function __construct(private readonly array $renewals)
            {
            }

            public function forCurrentCaller(): string
            {
                return 'Bearer old';
            }

            public function renew(#[\SensitiveParameter] string $refused): ?string
            {
                $this->refused[] = $refused;

                return $this->renewals[$refused] ?? null;
            }

            public function cacheScope(): string
            {
                return '';
            }
        };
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
