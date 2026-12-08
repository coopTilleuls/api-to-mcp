<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use ApiToMcp\Security\ProtectedResourceChallenge;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * The tools report a failed upstream request inside a successful MCP answer. A failed token exchange is not one of those:
 * the answer is replaced, while its status line can still be, by the challenge of an invalid token or by a 503.
 */
#[AsEventListener]
final readonly class UpstreamAuthorizationFailureListener
{
    /**
     * @param \Closure(): ProtectedResourceChallenge $challenge there is no protected resource to build one from outside oauth mode
     */
    public function __construct(
        #[AutowireServiceClosure(ProtectedResourceChallenge::class)]
        private \Closure $challenge,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        $failure = $event->getRequest()->attributes->get(TokenExchangeUpstreamAuthorization::FAILURE_ATTRIBUTE);
        if (!$event->isMainRequest() || !$failure instanceof UpstreamAuthorizationFailed) {
            return;
        }

        $event->setResponse($failure->callerTokenRefused ? ($this->challenge)()->invalidToken() : new JsonResponse(
            ['error' => 'temporarily_unavailable', 'error_description' => $failure->getMessage()],
            Response::HTTP_SERVICE_UNAVAILABLE,
        ));
    }
}
