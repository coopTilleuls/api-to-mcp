<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Controller\ResourceChangedController;
use App\Mercure\ListenerRegistry;
use App\Mercure\ResourceChangePublisher;
use Mcp\Schema\Notification\ResourceUpdatedNotification;
use Mcp\Server\Subscription\InMemoryNotificationBus;
use Mcp\Server\Subscription\NotificationBusInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ResourceChangedControllerTest extends TestCase
{
    private const string TOKEN = 'change-secret';
    private const string URI = 'https://api.example/books/1';

    private RecordingHub $hub;

    protected function setUp(): void
    {
        $this->hub = new RecordingHub();
    }

    public function testNotFoundWhenDisabled(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller(enabled: false)($this->request(['uri' => self::URI]));
    }

    public function testWithoutDelegationTheChangeGoesToTheNotificationBusOfTheSdk(): void
    {
        $bus = new InMemoryNotificationBus();

        $response = $this->controller(enabled: false, bus: $bus)($this->request(['uri' => self::URI]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"published":null}', $response->getContent());
        [$notifications] = $bus->since(0);
        $this->assertCount(1, $notifications);
        $this->assertInstanceOf(ResourceUpdatedNotification::class, $notifications[0]);
        $this->assertSame(self::URI, $notifications[0]->uri);
        $this->assertSame([], $this->hub->reads);
    }

    public function testTheBusIsLeftAloneWhenTheStreamsAreDelegated(): void
    {
        $bus = new InMemoryNotificationBus();
        $this->hub->listener(1, [self::URI]);

        $response = $this->controller(bus: $bus)($this->request(['uri' => self::URI]));

        $this->assertSame('{"published":1}', $response->getContent());
        $this->assertSame([], $bus->since(0)[0]);
    }

    public function testTheBusEndpointAsksForTheSecretToo(): void
    {
        $bus = new InMemoryNotificationBus();

        $response = $this->controller(enabled: false, bus: $bus)($this->request(['uri' => self::URI], 'Bearer nope'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame([], $bus->since(0)[0]);
    }

    #[DataProvider('refused')]
    public function testUnauthorized(?string $authorization, string $configured = self::TOKEN): void
    {
        $this->hub->listener(1, [self::URI]);

        $response = $this->controller(token: $configured)($this->request(['uri' => self::URI], $authorization));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame([], $this->hub->reads);
        $this->assertSame([], $this->hub->published);
    }

    /**
     * @return iterable<string, array{?string, 1?: string}>
     */
    public static function refused(): iterable
    {
        yield 'no header' => [null];
        yield 'wrong token' => ['Bearer nope'];
        yield 'not bearer' => ['Basic '.self::TOKEN];
        yield 'token not configured, empty bearer' => ['Bearer ', ''];
        yield 'token not configured, no header value' => ['Bearer', ''];
    }

    public function testPublishesTheChangeToTheListenersOfTheResource(): void
    {
        $this->hub->listener(1, [self::URI]);
        $this->hub->listener(2, ['https://api.example/books/2']);
        $this->hub->listener(3, [self::URI]);

        $response = $this->controller()($this->request(['uri' => self::URI]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('{"published":2}', $response->getContent());
        $this->assertCount(2, $this->hub->published);
    }

    #[DataProvider('malformed')]
    public function testBadRequest(string $content): void
    {
        $response = $this->controller()($this->request($content));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame([], $this->hub->reads);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'not json' => ['uri='.self::URI];
        yield 'no uri' => ['{}'];
        yield 'empty uri' => ['{"uri":""}'];
        yield 'uri is not a string' => ['{"uri":["a"]}'];
    }

    public function testAHubThatCannotBeReadIsABadGateway(): void
    {
        $this->hub->readStatus = 500;

        $this->assertSame(502, $this->controller()($this->request(['uri' => self::URI]))->getStatusCode());
    }

    private function controller(bool $enabled = true, string $token = self::TOKEN, ?NotificationBusInterface $bus = null): ResourceChangedController
    {
        $hub = $this->hub->hub();

        return new ResourceChangedController($enabled, $token, new ResourceChangePublisher(new ListenerRegistry($hub), $hub), $bus);
    }

    /**
     * @param array<string, mixed>|string $body
     */
    private function request(array|string $body, ?string $authorization = 'Bearer '.self::TOKEN): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $authorization) {
            $server['HTTP_AUTHORIZATION'] = $authorization;
        }

        return Request::create('/_mercure-stream/resource-changed', 'POST', server: $server, content: \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR));
    }
}
