<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

/**
 * A token exchange that gave no usable token. The message names the OAuth error code and the HTTP status, never the answer's body.
 */
class TokenExchangeException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?string $error = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
