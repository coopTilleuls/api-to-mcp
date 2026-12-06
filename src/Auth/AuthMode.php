<?php

declare(strict_types=1);

namespace App\Auth;

enum AuthMode: string
{
    case None = 'none';
    case Static = 'static';
    case OAuth = 'oauth';
}
