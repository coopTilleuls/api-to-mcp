<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Controller\MercureStreamLifecycleController;
use App\Mercure\ListenerRegistry;
use App\Mercure\ListenTopic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MercureStreamLifecycleControllerTest extends TestCase
{
    private const string TOKEN = 'lifecycle-secret';

    private RecordingHub $hub;

    protected function setUp(): void
    {
        $this->hub = new RecordingHub();
    }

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
        $this->assertSame([], $this->hub->published);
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
        $topic = $this->hub->listener($id, [])->toString();

        $response = $this->controller()($this->request($topic, 'ready'));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertCount(1, $this->hub->published);
        $this->assertSame(['topic', 'data', 'private', 'authorization'], array_keys($this->hub->published[0]));
        $this->assertSame($topic, $this->hub->published[0]['topic']);
        $this->assertSame('on', $this->hub->published[0]['private']);
        $this->assertMatchesRegularExpression('/^Authorization: Bearer [\w-]+\.[\w-]+\.[\w-]+$/', $this->hub->published[0]['authorization']);
        $this->assertSame(
            json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/subscriptions/acknowledged', 'params' => ['_meta' => ['io.modelcontextprotocol/subscriptionId' => $id], 'notifications' => new \stdClass()]], \JSON_UNESCAPED_SLASHES),
            $this->hub->published[0]['data'],
        );
        $this->assertStringContainsString('"notifications":{}', $this->hub->published[0]['data']);
    }

    public function testTheAcknowledgementListsTheResourcesOfTheStream(): void
    {
        $this->hub->listener(1, ['https://api.example/other']);
        $topic = $this->hub->listener(42, ['https://api.example/books/1', '/books/2'])->toString();

        $response = $this->controller()($this->request($topic, 'ready'));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"notifications/subscriptions/acknowledged","params":{"_meta":{"io.modelcontextprotocol/subscriptionId":42},"notifications":{"resourceSubscriptions":["https://api.example/books/1","/books/2"]}}}',
            $this->hub->published[0]['data'],
        );
    }

    public function testAStreamTheHubDoesNotHoldIsNotAcknowledged(): void
    {
        $response = $this->controller()($this->request(ListenTopic::forSubscription(1)->toString(), 'ready'));

        $this->assertSame(502, $response->getStatusCode());
        $this->assertSame([], $this->hub->published);
    }

    public function testAHubThatCannotBeReadIsABadGateway(): void
    {
        $topic = $this->hub->listener(1, [])->toString();
        $this->hub->readStatus = 500;

        $this->assertSame(502, $this->controller()($this->request($topic, 'ready'))->getStatusCode());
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
        $topic = $this->hub->listener(1, [])->toString();
        $this->hub->publishStatus = 403;

        $response = $this->controller()($this->request($topic, 'ready'));

        $this->assertSame(502, $response->getStatusCode());
    }

    #[DataProvider('quiet')]
    public function testNothingIsPublished(string $topic, string $state): void
    {
        $response = $this->controller()($this->request($topic, $state));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $this->hub->published);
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
        $hub = $this->hub->hub();

        return new MercureStreamLifecycleController($enabled, $token, new ListenerRegistry($hub), $hub);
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
