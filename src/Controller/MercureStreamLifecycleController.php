<?php

declare(strict_types=1);

namespace App\Controller;

use App\Mercure\HubTokenFactory;
use App\Mercure\ListenTopic;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsController]
final readonly class MercureStreamLifecycleController
{
    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        #[\SensitiveParameter]
        #[Autowire(env: 'MERCURE_STREAM_LIFECYCLE_TOKEN')]
        private string $lifecycleToken,
        #[Autowire(env: 'MERCURE_URL')]
        private string $hubUrl,
        private HubTokenFactory $tokens,
        // Never hydra.client: it is bound to the upstream API, and the hub is not that.
        #[Autowire(service: 'http_client')]
        private HttpClientInterface $client,
    ) {
    }

    #[Route('/_mercure-stream/lifecycle', name: 'mercure_stream_lifecycle', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if (!$this->enabled) {
            throw new NotFoundHttpException();
        }

        if (!$this->authorized($request)) {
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

    private function authorized(Request $request): bool
    {
        if ('' === $this->lifecycleToken) {
            return false;
        }

        $header = $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') && hash_equals($this->lifecycleToken, substr($header, 7));
    }

    private function acknowledge(ListenTopic $topic): Response
    {
        $name = $topic->toString();
        $data = json_encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/subscriptions/acknowledged',
            'params' => [
                '_meta' => ['io.modelcontextprotocol/subscriptionId' => $topic->id],
                'notifications' => new \stdClass(),
            ],
        ], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);

        try {
            $status = $this->client->request('POST', $this->hubUrl, [
                'auth_bearer' => $this->tokens->publisher($name),
                'body' => ['topic' => $name, 'data' => $data, 'private' => 'on'],
                'timeout' => 3,
                'max_duration' => 5,
                'max_redirects' => 0,
            ])->getStatusCode();
        } catch (ExceptionInterface) {
            return new Response('', Response::HTTP_BAD_GATEWAY);
        }

        return $status >= 200 && $status < 300 ? new Response('', Response::HTTP_NO_CONTENT) : new Response('', Response::HTTP_BAD_GATEWAY);
    }
}
