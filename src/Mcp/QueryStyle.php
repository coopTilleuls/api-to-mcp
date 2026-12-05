<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * The styles OpenAPI defines for a query parameter.
 */
enum QueryStyle: string
{
    case Form = 'form';
    case SpaceDelimited = 'spaceDelimited';
    case PipeDelimited = 'pipeDelimited';
    case DeepObject = 'deepObject';
}
