<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\HubTokenFactory;
use App\Mercure\ListenDelegationListener;
use App\Mercure\ListenTopic;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;

final class ListenDelegationListenerTest extends TestCase
{
    private bool $callbackRan = false;

    public function testDelegatesAListenStream(): void
    {
        $original = $this->stream();
        $original->headers->set('Content-Length', '12');
        $original->headers->set('Content-Encoding', 'gzip');
        $original->headers->set('X-Accel-Buffering', 'no');
        $event = $this->event($this->request(), $original);

        $this->listener()($event);

        $response = $event->getResponse();
        $this->assertNotSame($original, $response);
        $this->assertNotInstanceOf(StreamedResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertSame('text/event-stream', $response->headers->get('Content-Type'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $this->assertFalse($response->headers->has('Content-Length'));
        $this->assertFalse($response->headers->has('Content-Encoding'));
        $this->assertFalse($response->headers->has('Transfer-Encoding'));

        $topic = ListenTopic::fromString($response->headers->get('Mercure-Stream') ?? '');
        $this->assertNotNull($topic);
        $this->assertSame(7, $topic->id);
        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $response->headers->get('Mercure-Stream-Token') ?? '');
        $this->assertFalse($this->callbackRan, 'The original stream must never run');
    }

    public function testKeepsTheStringTypeOfTheId(): void
    {
        $event = $this->event($this->request(id: '7'), $this->stream());

        $this->listener()($event);

        $this->assertSame('7', ListenTopic::fromString($event->getResponse()->headers->get('Mercure-Stream') ?? '')?->id);
    }

    public function testTheHubTokenCarriesTheResourcesTheStreamIsFor(): void
    {
        $event = $this->event($this->request(params: ['notifications' => ['toolsListChanged' => true, 'resourceSubscriptions' => ['https://api.example/books/1', '/books/2']]]), $this->stream());

        $this->listener()($event);

        $token = $event->getResponse()->headers->get('Mercure-Stream-Token') ?? '';
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['uris' => ['https://api.example/books/1', '/books/2'], 'iat' => 1800000000], $claims['authorization_details'][0]['payload']);
    }

    public function testAStreamForNoResourceStillSaysWhenItWasOpened(): void
    {
        $event = $this->event($this->request(), $this->stream());

        $this->listener()($event);

        $token = $event->getResponse()->headers->get('Mercure-Stream-Token') ?? '';
        $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(['uris' => [], 'iat' => 1800000000], $claims['authorization_details'][0]['payload']);
    }

    public function testDisabled(): void
    {
        $original = $this->stream();
        $event = $this->event($this->request(), $original);

        $this->listener(enabled: false)($event);

        $this->assertSame($original, $event->getResponse());
    }

    public function testOtherMethod(): void
    {
        $original = $this->stream();
        $event = $this->event($this->request(method: 'tools/list'), $original);

        $this->listener()($event);

        $this->assertSame($original, $event->getResponse());
    }

    public function testNotOkResponse(): void
    {
        $original = new Response('nope', 400, ['Content-Type' => 'text/event-stream']);
        $event = $this->event($this->request(), $original);

        $this->listener()($event);

        $this->assertSame($original, $event->getResponse());
    }

    public function testNotAnEventStream(): void
    {
        $original = new Response('{}', 200, ['Content-Type' => 'application/json']);
        $event = $this->event($this->request(), $original);

        $this->listener()($event);

        $this->assertSame($original, $event->getResponse());
    }

    public function testOtherPath(): void
    {
        $original = $this->stream();
        $event = $this->event($this->request(path: '/other'), $original);

        $this->listener()($event);

        $this->assertSame($original, $event->getResponse());
    }

    public function testSubRequest(): void
    {
        $original = $this->stream();
        $event = $this->event($this->request(), $original, HttpKernelInterface::SUB_REQUEST);

        $this->listener()($event);

        $this->assertSame($original, $event->getResponse());
    }

    private function listener(bool $enabled = true): ListenDelegationListener
    {
        return new ListenDelegationListener($enabled, '/mcp', new HubTokenFactory('http://php/.well-known/mercure', 'https://localhost', 'subscriber-key-subscriber-key-00', 'publisher-key-publisher-key-0000', new MockClock('@1800000000')), new MockClock('@1800000000'));
    }

    private function stream(): StreamedResponse
    {
        return new StreamedResponse(function (): void {
            $this->callbackRan = true;
        }, 200, ['Content-Type' => 'text/event-stream; charset=UTF-8']);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function request(string $method = 'subscriptions/listen', string $path = '/mcp', int|string $id = 7, array $params = []): Request
    {
        return Request::create($path, 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_MCP_METHOD' => $method], content: json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params], \JSON_THROW_ON_ERROR));
    }

    private function event(Request $request, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): ResponseEvent
    {
        return new ResponseEvent($this->createStub(Kernel::class), $request, $type, $response);
    }
}
