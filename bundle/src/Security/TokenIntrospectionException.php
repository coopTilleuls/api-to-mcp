<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

/**
 * An introspection that did not say whether the token is active. The message names the HTTP status at most, never the answer's body.
 */
final class TokenIntrospectionException extends \RuntimeException
{
}
