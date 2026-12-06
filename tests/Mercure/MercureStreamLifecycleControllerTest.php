<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Controller\MercureStreamLifecycleController;
use App\Mercure\HubTokenFactory;
use App\Mercure\ListenTopic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MercureStreamLifecycleControllerTest extends TestCase
{
    private const string HUB = 'http://php/.well-known/mercure';
    private const string TOKEN = 'lifecycle-secret';

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $published = [];
    private int $hubStatus = 200;

    public function testNotFoundWhenDisabled(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller(enabled: false)($this->request(ListenTopic::forSubscription(1)->toString(), 'ready'));
    }

    #[DataProvider('refused')]
    public function testUnauthorized(?string $authorization, string $configured = self::TOKEN): void
    {
        $response = $this->controller(token: $configured)($this->request(ListenTopic::forSubscription(1)->toString(), 'ready', $authorization));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame([], $this->published);
    }

    /**
     * @return iterable<string, array{?string, 2?: string}>
     */
    public static function refused(): iterable
    {
        yield 'no header' => [null];
        yield 'wrong token' => ['Bearer nope'];
        yield 'not bearer' => ['Basic '.self::TOKEN];
        yield 'token not configured, empty bearer' => ['Bearer ', ''];
        yield 'token not configured, no header value' => ['Bearer', ''];
    }

    #[DataProvider('ids')]
    public function testReadyPublishesTheAcknowledgement(int|string $id): void
    {
        $topic = ListenTopic::forSubscription($id)->toString();

        $response = $this->controller()($this->request($topic, 'ready'));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertCount(1, $this->published);
        ['method' => $method, 'url' => $url, 'options' => $options] = $this->published[0];
        $this->assertSame('POST', $method);
        $this->assertSame(self::HUB, $url);
        $this->assertMatchesRegularExpression('/^Authorization: Bearer [\w-]+\.[\w-]+\.[\w-]+$/', implode("\n", array_filter($options['headers'], static fn (string $h): bool => str_starts_with($h, 'Authorization'))));
        parse_str($options['body'], $fields);
        $this->assertSame(['topic', 'data', 'private'], array_keys($fields));
        $this->assertSame($topic, $fields['topic']);
        $this->assertSame('on', $fields['private']);
        $this->assertSame(
            json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/subscriptions/acknowledged', 'params' => ['_meta' => ['io.modelcontextprotocol/subscriptionId' => $id], 'notifications' => new \stdClass()]], \JSON_UNESCAPED_SLASHES),
            $fields['data'],
        );
        $this->assertStringContainsString('"notifications":{}', $fields['data']);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function ids(): iterable
    {
        yield 'int' => [42];
        yield 'string' => ['abc-1'];
    }

    public function testHubFailureIsABadGateway(): void
    {
        $this->hubStatus = 403;

        $response = $this->controller()($this->request(ListenTopic::forSubscription(1)->toString(), 'ready'));

        $this->assertSame(502, $response->getStatusCode());
    }

    #[DataProvider('quiet')]
    public function testNothingIsPublished(string $topic, string $state): void
    {
        $response = $this->controller()($this->request($topic, $state));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $this->published);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quiet(): iterable
    {
        $topic = ListenTopic::forSubscription(1)->toString();

        yield 'complete' => [$topic, 'complete'];
        yield 'cancelled' => [$topic, 'cancelled'];
        yield 'unknown topic' => ['urn:other:topic', 'ready'];
    }

    private function controller(bool $enabled = true, string $token = self::TOKEN): MercureStreamLifecycleController
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->published[] = ['method' => $method, 'url' => $url, 'options' => $options];

            return new MockResponse('', ['http_code' => $this->hubStatus]);
        });

        return new MercureStreamLifecycleController($enabled, $token, self::HUB, new HubTokenFactory(self::HUB, 'https://localhost', 'subscriber-key-subscriber-key-00', 'publisher-key-publisher-key-0000'), $client);
    }

    private function request(string $topic, string $state, ?string $authorization = 'Bearer '.self::TOKEN): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $authorization) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        return Request::create('/_mercure-stream/lifecycle', 'POST', server: $server, content: json_encode(['topic' => $topic, 'state' => $state], \JSON_THROW_ON_ERROR));
    }
}
