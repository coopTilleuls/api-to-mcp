<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mercure\CallbackSecret;
use App\Mercure\Hub;
use App\Mercure\HubUnavailable;
use App\Mercure\HubUpdate;
use App\Mercure\ListenerRegistry;
use App\Mercure\ListenFrames;
use App\Mercure\ListenTopic;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class MercureStreamLifecycleController
{
    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        #[\SensitiveParameter]
        #[Autowire(env: 'MERCURE_STREAM_LIFECYCLE_TOKEN')]
        private string $lifecycleToken,
        private ListenerRegistry $listeners,
        private Hub $hub,
    ) {
    }

    #[Route('/_mercure-stream/lifecycle', name: 'mercure_stream_lifecycle', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            throw new NotFoundHttpException();
        }

        if (!CallbackSecret::presentedBy($request, $this->lifecycleToken)) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        try {
            $body = json_decode($request->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $topic = \is_array($body) && \is_string($body['topic'] ?? null) ? ListenTopic::fromString($body['topic']) : null;
        if ('ready' !== ($body['state'] ?? null) || null === $topic) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return $this->acknowledge($topic);
    }

    private function acknowledge(ListenTopic $topic): Response
    {
        // The callback only names the topic: what the stream is for is read back from the hub, which got it in the subscriber token.
        try {
            $listener = $this->listeners->find($topic);
        } catch (HubUnavailable) {
            $listener = null;
        }

        if (null === $listener) {
            return new Response('', Response::HTTP_BAD_GATEWAY);
        }

        $acknowledged = $this->hub->publish([new HubUpdate($topic->toString(), ListenFrames::acknowledged($topic->id, $listener->uris))]);

        return new Response('', [] === $acknowledged ? Response::HTTP_BAD_GATEWAY : Response::HTTP_NO_CONTENT);
    }
}
