<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * No credential could be obtained for the upstream request, which is not sent. A transport failure for whoever made the request;
 * {@see UpstreamAuthorizationFailureListener} turns it into the answer of the gateway.
 */
final class UpstreamAuthorizationFailed extends \RuntimeException implements TransportExceptionInterface
{
    /**
     * @param bool $callerTokenRefused true when the caller has to authenticate again, false when the gateway or the authorization server is at fault
     */
    public function __construct(string $message, public readonly bool $callerTokenRefused)
    {
        parent::__construct($message);
    }
}
