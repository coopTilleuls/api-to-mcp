<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Http\SameOriginHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class SameOriginHttpClientTest extends TestCase
{
    #[DataProvider('allowedUrls')]
    public function testAllowsSameOrigin(string $url, string $expected): void
    {
        $requested = [];
        $client = $this->client($requested);

        $client->request('GET', $url);

        $this->assertSame([$expected], $requested);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedUrls(): iterable
    {
        yield 'relative path' => ['/books/1', 'https://localhost/books/1'];
        yield 'relative without slash' => ['books/1', 'https://localhost/books/1'];
        yield 'absolute same origin' => ['https://localhost/books/1', 'https://localhost/books/1'];
        yield 'absolute same origin explicit default port' => ['https://localhost:443/books/1', 'https://localhost/books/1'];
        yield 'host case insensitive' => ['https://LOCALHOST/books/1', 'https://localhost/books/1'];
    }

    public function testAllowsSameOriginOnCustomPort(): void
    {
        $requested = [];
        $client = $this->client($requested, 'http://localhost:8080');

        $client->request('GET', 'http://localhost:8080/books');
        $client->request('GET', '/books');

        $this->assertSame(['http://localhost:8080/books', 'http://localhost:8080/books'], $requested);
    }

    #[DataProvider('rejectedUrls')]
    public function testRejectsAnotherOrigin(string $url): void
    {
        $requested = [];
        $client = $this->client($requested);

        try {
            $client->request('GET', $url);
            $this->fail('The request must be rejected.');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString($url, $e->getMessage());
        }

        $this->assertSame([], $requested, 'No request may reach the inner client.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedUrls(): iterable
    {
        yield 'another host' => ['https://evil.example/x'];
        yield 'another port' => ['https://localhost:8443/x'];
        yield 'another scheme' => ['http://localhost/x'];
        yield 'protocol relative' => ['//evil.example/x'];
        yield 'userinfo trick' => ['https://localhost@evil.example/'];
        yield 'metadata endpoint' => ['http://169.254.169.254/latest/meta-data'];
        yield 'backslash trick' => ['https://evil.example\@localhost/'];
        yield 'file scheme' => ['file:///etc/passwd'];
    }

    public function testRejectsAnotherOriginWhenBaseUsesDefaultPortImplicitly(): void
    {
        $requested = [];
        $client = $this->client($requested, 'https://api.example');

        $this->expectException(TransportExceptionInterface::class);

        try {
            $client->request('GET', 'https://api.example:444/x');
        } finally {
            $this->assertSame([], $requested);
        }
    }

    public function testFollowsARedirectWithinTheOriginByHand(): void
    {
        $requests = [];
        $client = new SameOriginHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['max_redirects']];

            return str_ends_with($url, '/old')
                ? new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location' => 'new?page=2']])
                : new MockResponse('moved');
        }, 'https://localhost'), 'https://localhost');

        $response = $client->request('GET', '/books/old');

        $this->assertSame('moved', $response->getContent());
        $this->assertSame([['GET', 'https://localhost/books/old', 0], ['GET', 'https://localhost/books/new?page=2', 0]], $requests);
    }

    public function testARedirectToAnotherOriginIsRefused(): void
    {
        $requests = [];
        $client = new SameOriginHttpClient(new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'http://169.254.169.254/latest/meta-data']]);
        }, 'https://localhost'), 'https://localhost');

        $response = $client->request('GET', '/books');

        try {
            $response->getStatusCode();
            $this->fail('The redirect to another origin must be refused.');
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('http://169.254.169.254/latest/meta-data', $e->getMessage());
        }
        $this->assertSame(['https://localhost/books'], $requests);
    }

    public function testASeeOtherRedirectOfAPostIsFollowedWithAGetWithoutBody(): void
    {
        $requests = [];
        $client = new SameOriginHttpClient(new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options['body'] ?? ''];

            return 'POST' === $method
                ? new MockResponse('', ['http_code' => 303, 'response_headers' => ['Location' => '/books/1']])
                : new MockResponse('created');
        }, 'https://localhost'), 'https://localhost');

        $response = $client->request('POST', '/books', ['body' => '{"title":"x"}']);

        $this->assertSame('created', $response->getContent());
        $this->assertSame([['POST', 'https://localhost/books', '{"title":"x"}'], ['GET', 'https://localhost/books/1', '']], $requests);
    }

    public function testRedirectsStopAtTheLimit(): void
    {
        $requests = 0;
        $client = new SameOriginHttpClient(new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => '/loop']]);
        }, 'https://localhost'), 'https://localhost');

        $this->assertSame(302, $client->request('GET', '/loop')->getStatusCode());
        $this->assertSame(6, $requests);
    }

    /**
     * @param list<string> $requested
     */
    private function client(array &$requested, string $base = 'https://localhost'): SameOriginHttpClient
    {
        return new SameOriginHttpClient(
            new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
                $requested[] = $url;

                return new MockResponse('{}');
            }, $base),
            $base,
        );
    }
}
