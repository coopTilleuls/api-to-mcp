<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

enum UpstreamAuthMode: string
{
    case None = 'none';
    case Static = 'static';
    case Exchange = 'exchange';
}
