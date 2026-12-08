<?php

declare(strict_types=1);

namespace ApiToMcp\ApiResource;

use ApiPlatform\Metadata\McpTool;
use ApiToMcp\State\ReadApiResourceProcessor;

#[McpTool(
    name: 'read_api_resource',
    description: 'Navigate to an API resource by URI. Returns its content and may discover new tools from hypermedia controls. Use this to explore the API: start with "/" to see the entrypoint, then follow links.',
    processor: ReadApiResourceProcessor::class,
    structuredContent: false,
)]
class ReadApiResource
{
    public string $uri;
}
