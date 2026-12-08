<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

/**
 * The authorization server no longer accepts the subject token: its bearer has to get a new one, the client did nothing wrong.
 */
final class SubjectTokenRefusedException extends TokenExchangeException
{
}
