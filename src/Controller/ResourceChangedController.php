<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mercure\CallbackSecret;
use App\Mercure\HubUnavailable;
use App\Mercure\ResourceChangePublisher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ResourceChangedController
{
    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        #[\SensitiveParameter]
        #[Autowire(env: 'MCP_RESOURCE_CHANGE_TOKEN')]
        private string $token,
        private ResourceChangePublisher $publisher,
    ) {
    }

    #[Route('/_mercure-stream/resource-changed', name: 'mercure_stream_resource_changed', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            throw new NotFoundHttpException();
        }

        if (!CallbackSecret::presentedBy($request, $this->token)) {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }

        try {
            $body = json_decode($request->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $uri = \is_array($body) ? ($body['uri'] ?? null) : null;
        if (!\is_string($uri) || '' === $uri) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        try {
            return new JsonResponse(['published' => $this->publisher->changed($uri)]);
        } catch (HubUnavailable) {
            return new Response('', Response::HTTP_BAD_GATEWAY);
        }
    }
}
