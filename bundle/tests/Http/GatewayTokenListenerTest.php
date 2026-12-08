<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Http;

use ApiToMcp\Http\GatewayTokenListener;
use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Security\KeyedHash;
use Mcp\Server\Transport\StreamableHttpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class GatewayTokenListenerTest extends TestCase
{
    public function testAnUnknownTokenIsRefusedOnTheConfiguredPath(): void
    {
        $event = $this->dispatch('/gateway', 'Bearer forged');

        $this->assertSame(401, $event->getResponse()?->getStatusCode());
    }

    public function testAKnownTokenNamesThePrincipalOnTheConfiguredPath(): void
    {
        $event = $this->dispatch('/gateway', 'Bearer gw-admin');

        $this->assertNull($event->getResponse());
        $this->assertSame('gateway-token:' . hash('sha256', 'gw-admin'), $event->getRequest()->attributes->get(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE));
    }

    public function testAnotherPathIsLeftAlone(): void
    {
        $this->assertNull($this->dispatch('/mcp', 'Bearer forged')->getResponse());
    }

    private function dispatch(string $path, string $authorization): RequestEvent
    {
        $request = Request::create($path, 'POST', server: ['HTTP_AUTHORIZATION' => $authorization]);
        $stack = new RequestStack();
        $stack->push($request);

        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        new GatewayTokenListener(new UpstreamCredentials(['gw-admin' => 'Bearer upstream-admin'], $stack, new KeyedHash('secret')), '/gateway')($event);

        return $event;
    }
}
