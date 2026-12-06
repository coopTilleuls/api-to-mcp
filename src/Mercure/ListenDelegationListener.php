<?php

declare(strict_types=1);

namespace App\Mercure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

#[AsEventListener]
final readonly class ListenDelegationListener
{
    private const array DROPPED_HEADERS = ['Content-Length', 'Content-Encoding', 'Transfer-Encoding'];

    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        #[Autowire(param: 'app.mcp.path')]
        private string $path,
        private HubTokenFactory $tokens,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $original = $event->getResponse();

        if (!$this->enabled
            || !$event->isMainRequest()
            || !$request->isMethod('POST')
            || $request->getPathInfo() !== $this->path
            || 'subscriptions/listen' !== $request->headers->get('Mcp-Method')
            || Response::HTTP_OK !== $original->getStatusCode()
            || !str_starts_with($original->headers->get('Content-Type', ''), 'text/event-stream')
        ) {
            return;
        }

        $id = $this->id($request);
        if (null === $id) {
            return;
        }

        $topic = ListenTopic::forSubscription($id)->toString();
        $response = new Response('', Response::HTTP_OK, ['Content-Type' => 'text/event-stream']);
        foreach ($original->headers->allPreserveCase() as $name => $values) {
            if (!\in_array($name, self::DROPPED_HEADERS, true)) {
                $response->headers->set($name, $values);
            }
        }
        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Mercure-Stream', $topic);
        $response->headers->set('Mercure-Stream-Token', $this->tokens->subscriber($topic));

        $event->setResponse($response);
    }

    private function id(Request $request): int|string|null
    {
        try {
            $body = json_decode($request->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $id = \is_array($body) ? ($body['id'] ?? null) : null;

        return \is_int($id) || \is_string($id) ? $id : null;
    }
}
