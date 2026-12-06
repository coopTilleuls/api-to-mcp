<?php

declare(strict_types=1);

namespace App\Mercure;

use Symfony\Component\HttpFoundation\Request;

final class CallbackSecret
{
    /**
     * An unset secret refuses everybody: an internal endpoint is closed until it is configured.
     */
    public static function presentedBy(Request $request, #[\SensitiveParameter] string $secret): bool
    {
        if ('' === $secret) {
            return false;
        }

        $header = $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') && hash_equals($secret, substr($header, 7));
    }
}
