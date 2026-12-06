<?php

declare(strict_types=1);

namespace App\Auth;

enum UpstreamAuthMode: string
{
    case None = 'none';
    case Static = 'static';
    case Exchange = 'exchange';
}
