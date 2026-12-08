<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Names the allowed origin on every answer of the MCP endpoint, the ones the firewall gives included: the MCP transport
 * never sees those, and its own CORS middleware, which lists the methods and headers of a preflight, is given no origin by the bundle.
 */
#[AsEventListener(event: ResponseEvent::class)]
final readonly class CorsListener
{
    private const string MAX_AGE = '600';

    public function __construct(private CorsPolicy $policy)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();

        if ($this->policy->variesOnOrigin($request)) {
            $response->setVary('Origin', false);
        }

        $origin = $this->policy->allowedOrigin($request);
        if (null === $origin) {
            return;
        }

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        if ($this->policy->allowsPreflight($request)) {
            $response->headers->set('Access-Control-Max-Age', self::MAX_AGE);
        }
    }
}
