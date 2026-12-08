<?php

declare(strict_types=1);

namespace ApiToMcp\Auth;

enum AuthMode: string
{
    case None = 'none';
    case Static = 'static';
    case OAuth = 'oauth';
}
