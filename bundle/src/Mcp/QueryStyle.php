<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp;

enum QueryStyle: string
{
    case Form = 'form';
    case SpaceDelimited = 'spaceDelimited';
    case PipeDelimited = 'pipeDelimited';
    case DeepObject = 'deepObject';
}
