<?php

declare(strict_types=1);

namespace ApiToMcp\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\McpTool;
use ApiToMcp\State\InvokeApiOperationProcessor;

#[McpTool(
    name: self::TOOL_NAME,
    description: 'Invoke an operation or an action that read_api_resource listed for a resource. Pass the resource URI, then either the method of one of its operations or the name of one of its actions, and a payload matching its inputSchema (query parameters for GET, request body otherwise). Only what the resource lists right now is accepted.',
    processor: InvokeApiOperationProcessor::class,
    structuredContent: false,
)]
class InvokeApiOperation
{
    public const string TOOL_NAME = 'invoke_api_operation';

    #[ApiProperty(description: 'URI of the resource the operation applies to: the resource itself, or the URI of a member for memberOperations')]
    public string $uri;

    // A property declaring its `schema` is served as declared: its description has to be in it.
    #[ApiProperty(schema: ['description' => 'HTTP method of the operation, when invoking one of the listed operations', 'type' => 'string', 'enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']])]
    public ?string $method = null;

    #[ApiProperty(schema: ['description' => 'Name of the action, when invoking one of the listed actions', 'type' => 'string'])]
    public ?string $action = null;

    /** @var array<string, mixed> */
    #[ApiProperty(schema: ['description' => 'Payload matching the inputSchema of the operation or action', 'type' => 'object'])]
    public array $payload = [];
}
