<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use Mcp\Server\Transport\StreamableHttpTransport;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

#[AsEventListener(event: RequestEvent::class, priority: 64)]
final readonly class GatewayTokenListener
{
    public function __construct(
        private UpstreamCredentials $credentials,
        private string $path,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $this->path !== $request->getPathInfo() || !$this->credentials->enabled() || !$request->headers->has('Authorization')) {
            return;
        }

        $token = $this->credentials->callerToken();
        if (null !== $token && $this->credentials->knows($token)) {
            // No firewall here, so no Symfony user: without this a legacy session would serve every gateway token.
            $request->attributes->set(StreamableHttpTransport::PRINCIPAL_ATTRIBUTE, 'gateway-token:' . hash('sha256', $token));

            return;
        }

        $event->setResponse(new JsonResponse(
            ['error' => 'invalid_token', 'error_description' => 'The bearer token is not a known gateway token.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer'],
        ));
    }
}
