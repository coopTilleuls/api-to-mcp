<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiToMcp\Mcp\DiscoveryMode;
use ApiToMcp\Mcp\DiscoveryModeResolver;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Functional tests for the MCP JSON-RPC endpoint.
 *
 * Requires the demo API (Hydra) running at UPSTREAM_BASE_URL (https://localhost in .env.test).
 * Tests exercise the full 3-phase lazy discovery model and dynamic tool execution.
 */
class McpEndpointTest extends WebTestCase
{
    private KernelBrowser $browser;
    private string $defaultLegacyDiscoveryMode;

    protected function setUp(): void
    {
        $this->defaultLegacyDiscoveryMode = $_SERVER['MCP_LEGACY_DISCOVERY_MODE'];
        $this->browser = static::createClient();
        // The pool is on disk and outlives a test: docs cached by one fixture would answer for another.
        static::getContainer()->get('cache.app')->clear();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['OPENAPI_DOCUMENT_URL'], $_SERVER['UPSTREAM_CREDENTIALS'], $_SERVER['UPSTREAM_ACCEPT']);
        $this->useLegacyDiscoveryMode($this->defaultLegacyDiscoveryMode);
        parent::tearDown();
    }

    private function useLegacyDiscoveryMode(string $mode): void
    {
        $_SERVER['MCP_LEGACY_DISCOVERY_MODE'] = $_ENV['MCP_LEGACY_DISCOVERY_MODE'] = $mode;
    }

    /**
     * Send a JSON-RPC request to /mcp and return the decoded result.
     *
     * Handles both plain JSON and SSE (text/event-stream) responses.
     * For SSE, returns the last JSON-RPC response message found.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function jsonRpc(?string $sessionId, int $id, string $method, array $params = [], ?string $authorization = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $sessionId) {
            $headers['HTTP_MCP_SESSION_ID'] = $sessionId;
        }
        if (null !== $authorization) {
            $headers['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->browser->request('POST', '/mcp', [], [], $headers, json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]));

        $response = $this->browser->getResponse();
        $contentType = $response->headers->get('Content-Type', '');

        // StreamedResponse::getContent() returns false — capture via output buffering
        $body = $response->getContent();
        if (false === $body) {
            ob_start();
            $response->sendContent();
            $body = ob_get_clean();
        }

        if (str_contains($contentType, 'text/event-stream')) {
            return $this->parseLastSseResponse($body, $id);
        }

        return json_decode($body, true);
    }

    /**
     * Parse SSE event stream and return the last JSON-RPC response (matching the given id).
     * Also captures all messages for assertion purposes in $this->lastSseMessages.
     *
     * @var list<array<string, mixed>>
     */
    private array $lastSseMessages = [];

    /** @var array<string, mixed> */
    private array $lastInitializeResult = [];

    /**
     * @return array<string, mixed>
     */
    private function parseLastSseResponse(string $body, int $expectedId): array
    {
        $this->lastSseMessages = $this->parseSseEvents($body);

        // Find the response matching our request ID
        foreach (array_reverse($this->lastSseMessages) as $msg) {
            if (isset($msg['id']) && $msg['id'] === $expectedId) {
                return $msg;
            }
        }

        // Fallback: return the last message
        return end($this->lastSseMessages) ?: ['error' => 'No SSE messages found'];
    }

    /**
     * Parse SSE body into array of decoded JSON-RPC messages.
     *
     * Format: "event: message\ndata: {json}\n\n"
     *
     * @return list<array<string, mixed>>
     */
    private function parseSseEvents(string $body): array
    {
        $messages = [];
        $blocks = preg_split('/\n\n+/', trim($body));

        foreach ($blocks as $block) {
            $block = trim($block);
            if ('' === $block) {
                continue;
            }

            // Extract data lines
            foreach (explode("\n", $block) as $line) {
                if (str_starts_with($line, 'data: ')) {
                    $json = substr($line, 6);
                    $decoded = json_decode($json, true);
                    if (null !== $decoded) {
                        $messages[] = $decoded;
                    }
                }
            }
        }

        return $messages;
    }

    /**
     * Initialize an MCP session and return the session ID.
     *
     * @param array<string, mixed> $capabilities
     */
    private function initializeSession(array $capabilities = [], ?string $authorization = null): string
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $authorization) {
            $headers['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->browser->request('POST', '/mcp', [], [], $headers, json_encode([
            'jsonrpc' => '2.0',
            'id' => 0,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) $capabilities,
                'clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
            ],
        ]));

        $response = $this->browser->getResponse();
        $sessionId = $response->headers->get('Mcp-Session-Id');

        $this->assertNotNull($sessionId, 'Session ID must be returned on initialize');
        $this->assertNotEmpty($sessionId);

        $body = json_decode($response->getContent(), true);
        $this->lastInitializeResult = $body['result'] ?? [];
        $this->assertArrayHasKey('result', $body, 'Initialize must return a result');
        $this->assertArrayHasKey('serverInfo', $body['result'], 'Initialize result must contain serverInfo');

        return $sessionId;
    }

    /**
     * Navigate entrypoint + collection to trigger Phase 1 + Phase 2 discovery.
     */
    private function discoverTools(string $sessionId, string $collectionUri): void
    {
        // Phase 1: entrypoint
        $this->jsonRpc($sessionId, 100, 'tools/call', [
            'name' => 'read_api_resource',
            'arguments' => ['uri' => '/'],
        ]);

        // Phase 2: collection visit (triggers tool registration)
        $this->jsonRpc($sessionId, 101, 'tools/call', [
            'name' => 'read_api_resource',
            'arguments' => ['uri' => $collectionUri],
        ]);
    }

    /**
     * Get the list of tools and return as an array keyed by tool name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function getToolsByName(string $sessionId, int $id = 200): array
    {
        $response = $this->jsonRpc($sessionId, $id, 'tools/list');
        $tools = $response['result']['tools'] ?? [];

        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool['name']] = $tool;
        }

        return $byName;
    }

    /**
     * @param list<array{string, string}> $calls
     */
    private function upstreamWithUnavailablePublishAction(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = [$method, $url];

            return match ($url) {
                'https://localhost/books/42' => new MockResponse(json_encode([
                    '@context' => [
                        '@vocab' => 'https://localhost/unavailable-action-docs.jsonld#',
                        'potentialAction' => ['@id' => 'https://schema.org/potentialAction', '@context' => ['@vocab' => 'https://schema.org/']],
                    ],
                    '@id' => '/books/42',
                    '@type' => 'Book',
                    'status' => 'draft',
                    'potentialAction' => [['@type' => 'PublishAction', 'description' => 'This book cannot be published.']],
                ]), ['response_headers' => ['link' => ['<https://localhost/unavailable-action-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]]),
                'https://localhost/unavailable-action-docs.jsonld' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/unavailable-action-docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Book',
                        '@type' => 'Class',
                        'title' => 'Book',
                        'supportedOperation' => [['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook']],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    /**
     * Extract text content from a tools/call response.
     *
     * @param array<string, mixed> $response
     */
    private function extractText(array $response): string
    {
        $content = $response['result']['content'] ?? [];

        $texts = [];
        foreach ($content as $item) {
            if ('text' === ($item['type'] ?? '')) {
                $texts[] = $item['text'];
            }
        }

        return implode("\n", $texts);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $capabilities
     *
     * @return array<string, mixed>
     */
    private function statelessRpc(int $id, string $method, array $params = [], array $capabilities = [], ?string $authorization = null): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) $capabilities,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
        ];

        $headers = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => $method,
        ];
        if (isset($params['name'])) {
            $headers['HTTP_MCP_NAME'] = $params['name'];
        }
        if (null !== $authorization) {
            $headers['HTTP_AUTHORIZATION'] = $authorization;
        }

        $this->browser->request('POST', '/mcp', [], [], $headers, json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params,
        ]));

        $response = $this->browser->getResponse();
        if (401 === $response->getStatusCode()) {
            return ['unauthorized' => json_decode($response->getContent(), true)];
        }
        $this->assertNull($response->headers->get('Mcp-Session-Id'), 'A 2026-07-28 answer must not mint a session');

        $body = $response->getContent();
        if (false === $body) {
            ob_start();
            $response->sendContent();
            $body = ob_get_clean();
        }

        if (str_contains($response->headers->get('Content-Type', ''), 'text/event-stream')) {
            return $this->parseLastSseResponse($body, $id);
        }

        return json_decode($body, true);
    }

    /**
     * @return list<string>
     */
    private function statelessToolNames(int $id): array
    {
        $names = array_column($this->statelessRpc($id, 'tools/list')['result']['tools'] ?? [], 'name');
        sort($names);

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return array<string, array<string, mixed>>
     */
    private function operationsByMethod(array $operations): array
    {
        return array_column($operations, null, 'method');
    }

    #[Group('live')]
    public function testStatelessToolListNeverChanges(): void
    {
        $expected = ['invoke_api_operation', 'read_api_resource'];

        $this->assertSame($expected, $this->statelessToolNames(1));

        $this->statelessRpc(2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/']]);
        $this->assertSame($expected, $this->statelessToolNames(3));

        $this->statelessRpc(4, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);
        $this->assertSame($expected, $this->statelessToolNames(5));
    }

    public function testInvokeToolSchemaDescribesEveryArgument(): void
    {
        $tools = array_column($this->statelessRpc(1, 'tools/list')['result']['tools'] ?? [], null, 'name');
        $properties = $tools['invoke_api_operation']['inputSchema']['properties'];

        $this->assertSame(
            [
                'uri' => 'URI of the resource the operation applies to: the resource itself, or the URI of a member for memberOperations',
                'method' => 'HTTP method of the operation, when invoking one of the listed operations',
                'action' => 'Name of the action, when invoking one of the listed actions',
                'payload' => 'Payload matching the inputSchema of the operation or action',
            ],
            array_map(static fn (array $property): ?string => $property['description'] ?? null, $properties),
            json_encode($tools['invoke_api_operation']['inputSchema'], \JSON_UNESCAPED_SLASHES),
        );
        $this->assertSame(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $properties['method']['enum']);
        $this->assertSame('object', $properties['payload']['type']);
    }

    #[Group('live')]
    public function testStatelessCollectionReadReturnsOperationsWithSchemas(): void
    {
        $response = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);

        $this->assertArrayHasKey('result', $response, json_encode($response));
        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response['result']));
        $structured = $response['result']['structuredContent'] ?? null;
        $this->assertIsArray($structured);
        $this->assertSame('/books', $structured['resource']['@id']);
        $this->assertSame($structured, json_decode($this->extractText($response), true), 'Text content mirrors structuredContent for clients that only read text');

        $operations = $this->operationsByMethod($structured['operations']);
        $this->assertSame('/books', $operations['GET']['uri']);
        $this->assertArrayHasKey('title', $operations['GET']['inputSchema']['properties'], 'Search mapping exposed as GET input');
        $this->assertSame('/books', $operations['POST']['uri']);
        $this->assertContains('book', $operations['POST']['inputSchema']['required']);
        $this->assertArrayNotHasKey('uri', $operations['POST']['inputSchema']['properties']);

        $memberOperations = $this->operationsByMethod($structured['memberOperations']);
        $this->assertArrayHasKey('PATCH', $memberOperations);
        $this->assertArrayHasKey('DELETE', $memberOperations);
        $this->assertArrayHasKey('condition', $memberOperations['PATCH']['inputSchema']['properties']);
        $this->assertArrayNotHasKey('required', $memberOperations['PATCH']['inputSchema']);
    }

    public function testStatelessInlineOperationsOverrideClassOperations(): void
    {
        $upstream = new MockHttpClient(static function (string $method, string $url): MockResponse {
            $docsLink = ['link' => ['<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']];

            return match ($url) {
                'https://localhost/orders/1' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'https://localhost/docs.jsonld#', 'hydra' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/orders/1',
                    '@type' => 'Order',
                    'status' => 'shipped',
                    'hydra:operation' => [
                        ['@type' => 'hydra:Operation', 'hydra:method' => 'GET', 'hydra:title' => 'getOrder'],
                        ['@type' => 'hydra:Operation', 'hydra:method' => 'POST', 'hydra:title' => 'returnOrder', 'hydra:description' => 'Return a shipped order'],
                    ],
                ]), ['response_headers' => $docsLink]),
                'https://localhost/docs.jsonld' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Order',
                        '@type' => 'Class',
                        'title' => 'Order',
                        'supportedOperation' => [
                            ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getOrder'],
                            ['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchOrder'],
                            ['@type' => 'Operation', 'method' => 'DELETE', 'title' => 'deleteOrder'],
                        ],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
        static::getContainer()->set('api_to_mcp.upstream_client', $upstream);

        $response = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/orders/1']]);

        $this->assertArrayHasKey('result', $response, json_encode($response));
        $operations = $this->operationsByMethod($response['result']['structuredContent']['operations']);
        $this->assertEqualsCanonicalizing(['GET', 'POST'], array_keys($operations), 'Inline operations replace the class-level set of this resource');
        $this->assertSame('returnOrder', $operations['POST']['title']);
        $this->assertSame('/orders/1', $operations['POST']['uri']);
    }

    public function testStatelessPotentialActionIsInvokedByNameOnTheResourceOfferingIt(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        $upstream = new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = [$method, $url];
            $docsLink = ['link' => ['<https://localhost/publication-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']];
            $book = static fn (int $id, array $extra): MockResponse => new MockResponse(json_encode([
                '@context' => [
                    '@vocab' => 'https://localhost/publication-docs.jsonld#',
                    'potentialAction' => ['@id' => 'https://schema.org/potentialAction', '@context' => ['@vocab' => 'https://schema.org/']],
                ],
                '@id' => "/books/{$id}",
                '@type' => 'Book',
                'status' => 'draft',
            ] + $extra), ['response_headers' => $docsLink]);

            return match ($url) {
                'https://localhost/books/1' => $book(1, ['potentialAction' => [[
                    '@type' => 'PublishAction',
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/1/publication', 'httpMethod' => 'POST'],
                ]]]),
                'https://localhost/books/2' => $book(2, []),
                'https://localhost/books/1/publication' => new MockResponse('{"status":"published"}'),
                'https://localhost/publication-docs.jsonld' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/publication-docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Book',
                        '@type' => 'Class',
                        'title' => 'Book',
                        'supportedOperation' => [
                            ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook'],
                            ['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchBook'],
                        ],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
        static::getContainer()->set('api_to_mcp.upstream_client', $upstream);

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $described = $read['result']['structuredContent'];
        $this->assertEqualsCanonicalizing(['GET', 'PATCH'], array_keys($this->operationsByMethod($described['operations'])), 'Actions add to the class operations');
        $this->assertSame(['publish'], array_column($described['actions'], 'action'));
        $this->assertSame(['action', 'description', 'inputSchema'], array_keys($described['actions'][0]), 'The target stays on the gateway');

        $published = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1', 'action' => 'publish', 'payload' => new \stdClass()]]);

        $this->assertArrayHasKey('result', $published, 'An empty payload object is a valid payload: ' . json_encode($published));
        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $this->assertContains(['POST', 'https://localhost/books/1/publication'], $calls);

        $refused = $this->statelessRpc(3, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/2', 'action' => 'publish']]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertStringContainsString('publish is not an action /books/2 offers right now', $this->extractText($refused));
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => 'POST' === $call[0] && str_contains($call[1], '/books/2')));

        $neither = $this->statelessRpc(4, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1']]);
        $this->assertTrue($neither['result']['isError'] ?? isset($neither['error']), json_encode($neither));
    }

    public function testStatelessPotentialActionUrlTemplateIsExpandedWithItsNamedInputs(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options['body'] ?? ''];

            return match ($url) {
                'https://localhost/books/1' => new MockResponse(json_encode([
                    '@context' => [
                        '@vocab' => 'https://localhost/docs.jsonld#',
                        'potentialAction' => ['@id' => 'https://schema.org/potentialAction', '@context' => ['@vocab' => 'https://schema.org/']],
                    ],
                    '@id' => '/books/1',
                    '@type' => 'Book',
                    'potentialAction' => [[
                        '@type' => 'ReviewAction',
                        'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/1/reviews{?lang}', 'httpMethod' => 'POST'],
                        'inLanguage-input' => 'name=lang',
                        'result' => ['@type' => 'Review', 'reviewBody-input' => 'required name=body'],
                    ]],
                ])),
                default => new MockResponse('{}', ['http_code' => 201]),
            };
        }, 'https://localhost'));

        $reviewed = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1', 'action' => 'review', 'payload' => ['lang' => 'fr', 'body' => 'Great']]]);

        $this->assertFalse($reviewed['result']['isError'] ?? true, json_encode($reviewed));
        $this->assertContains(['POST', 'https://localhost/books/1/reviews?lang=fr', '{"body":"Great"}'], $calls);
    }

    public function testStatelessClassOperationsComeFromTheClassTheResourceTypeNamesInDocumentationUnderASubPath(): void
    {
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(static fn (string $method, string $url): MockResponse => match ($url) {
            'https://localhost/api/books/1' => new MockResponse(json_encode([
                '@context' => ['@vocab' => 'https://localhost/api/docs.jsonld#'],
                '@id' => '/api/books/1',
                '@type' => 'Book',
            ]), ['response_headers' => ['content-type' => 'application/ld+json', 'link' => '<https://localhost/api/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]),
            'https://localhost/api/docs.jsonld' => new MockResponse(json_encode([
                '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                '@id' => 'docs.jsonld',
                '@type' => 'ApiDocumentation',
                'supportedClass' => [
                    ['@id' => 'https://schema.org/Book', '@type' => 'Class', 'title' => 'Book', 'supportedOperation' => [['@type' => 'Operation', 'method' => 'DELETE', 'title' => 'deleteSchemaBook']]],
                    ['@id' => '#Book', '@type' => 'Class', 'title' => 'Book', 'supportedOperation' => [['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchBook']]],
                ],
            ])),
            default => new MockResponse('', ['http_code' => 404]),
        }, 'https://localhost'));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/books/1']]);

        $this->assertSame(['PATCH'], array_column($read['result']['structuredContent']['operations'] ?? [], 'method'), json_encode($read));
    }

    public function testStatelessPotentialActionWithoutTargetIsListedAsUnavailable(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithUnavailablePublishAction($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/42']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertSame(
            [['action' => 'publish', 'available' => false, 'reason' => 'This book cannot be published.']],
            $read['result']['structuredContent']['actions'],
        );
    }

    public function testStatelessUnavailablePotentialActionIsRefusedWithoutUpstreamWrite(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithUnavailablePublishAction($calls));

        $refused = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/42', 'action' => 'publish']]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertSame('publish is not available on /books/42 right now: This book cannot be published.', $this->extractText($refused));
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => 'GET' !== $call[0]));
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function halFormsUpstream(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options];
            $halForms = ['response_headers' => ['content-type' => 'application/prs.hal-forms+json']];
            $book = static fn (int $id, array $templates): MockResponse => new MockResponse(json_encode([
                'title' => 'Hyperion',
                'status' => 'draft',
                '_links' => ['self' => ['href' => "/hal/books/{$id}"], 'author' => ['href' => '/hal/authors/7']],
            ] + ([] === $templates ? [] : ['_templates' => $templates])), $halForms);

            return match ([$method, $url]) {
                ['GET', 'https://localhost/hal/books/1'] => $book(1, ['publish' => ['title' => 'Publish the book', 'method' => 'POST', 'target' => '/hal/books/1/publication', 'properties' => []]]),
                ['GET', 'https://localhost/hal/books/2'] => $book(2, []),
                ['POST', 'https://localhost/hal/books/1/publication'] => new MockResponse('{"status":"published"}', $halForms),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    public function testStatelessHalFormsTemplateIsInvokedByName(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->halFormsUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/hal/books/1']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $described = $read['result']['structuredContent'];
        $this->assertSame(['publish'], array_column($described['actions'], 'action'));
        $this->assertSame([['rel' => 'author', 'uri' => '/hal/authors/7']], $described['links']);
        $this->assertArrayNotHasKey('_templates', $described['resource']);

        $published = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/hal/books/1', 'action' => 'publish', 'payload' => new \stdClass()]]);

        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $posts = array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0]));
        $this->assertCount(1, $posts);
        $this->assertSame('https://localhost/hal/books/1/publication', $posts[0][1]);
        $this->assertContains('Content-Type: application/json', $posts[0][2]['headers']);
        $this->assertSame('{}', $posts[0][2]['body'], 'An empty payload is an empty object');
    }

    public function testStatelessHalFormsMissingTemplateIsRefusedWithoutUpstreamWrite(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->halFormsUpstream($calls));

        $refused = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/hal/books/2', 'action' => 'publish']]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertStringContainsString('publish is not an action /hal/books/2 offers right now', $this->extractText($refused));
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => 'GET' !== $call[0]));
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function openApiUpstream(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options];
            $json = ['response_headers' => ['content-type' => 'application/json', 'link' => ['</oas/openapi.json>; rel="service-desc"']]];
            $id = ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']];

            return match ([$method, $url]) {
                ['GET', 'https://localhost/oas/books/42'] => new MockResponse('{"id":42,"title":"Hyperion","status":"draft"}', $json),
                ['GET', 'https://localhost/oas/books'] => new MockResponse('{"items":[{"id":42,"title":"Hyperion"},{"id":43,"title":"Endymion"}],"total":2}', $json),
                ['POST', 'https://localhost/oas/books/42/publication'] => new MockResponse('{"id":42,"status":"published"}', $json),
                ['GET', 'https://localhost/oas/openapi.json'] => new MockResponse(json_encode([
                    'openapi' => '3.1.0',
                    'info' => ['title' => 'Books', 'version' => '1'],
                    'servers' => [['url' => '/oas']],
                    'paths' => [
                        '/books' => ['get' => ['operationId' => 'listBooks']],
                        '/books/{id}' => [
                            'parameters' => [$id],
                            'get' => ['operationId' => 'getBook'],
                            'patch' => ['operationId' => 'patchBook', 'requestBody' => ['content' => ['application/merge-patch+json' => ['schema' => [
                                'type' => 'object',
                                'properties' => ['title' => ['type' => 'string'], 'status' => ['type' => 'string', 'readOnly' => true]],
                            ]]]]],
                            'delete' => ['operationId' => 'deleteBook'],
                        ],
                        '/books/{id}/publication' => ['parameters' => [$id], 'post' => ['operationId' => 'publishBook', 'summary' => 'Publish the book']],
                    ],
                ]), ['response_headers' => ['content-type' => 'application/json']]),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    public function testStatelessOpenApiMemberListsOperationsAndActions(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/oas/books/42']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $described = $read['result']['structuredContent'];
        $this->assertSame('Hyperion', $described['resource']['title']);
        $this->assertEqualsCanonicalizing(['GET', 'PATCH', 'DELETE'], array_keys($this->operationsByMethod($described['operations'])));
        $this->assertSame(['publish_book'], array_column($described['actions'], 'action'));

        $rejected = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/oas/books/42', 'method' => 'PATCH', 'payload' => ['status' => 'published']]]);

        $this->assertTrue($rejected['result']['isError'] ?? false, json_encode($rejected));
        $this->assertStringContainsString('nothing was sent upstream', $this->extractText($rejected));
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => 'PATCH' === $call[0]));

        $published = $this->statelessRpc(3, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/oas/books/42', 'action' => 'publish_book', 'payload' => new \stdClass()]]);

        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $this->assertContains(['POST', 'https://localhost/oas/books/42/publication'], array_map(static fn (array $call): array => [$call[0], $call[1]], $calls));
    }

    public function testStatelessOpenApiCollectionLinksEachMember(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/oas/books']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertSame([
            ['rel' => 'item', 'uri' => '/oas/books/42', 'title' => 'Hyperion'],
            ['rel' => 'item', 'uri' => '/oas/books/43', 'title' => 'Endymion'],
        ], $read['result']['structuredContent']['links']);
    }

    public function testStatelessGetWithAQueryIsDescribedLikeARead(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiWithoutLinksUpstream($calls));

        $filtered = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/findByStatus', 'method' => 'GET', 'payload' => ['status' => 'sold']]]);

        $this->assertFalse($filtered['result']['isError'] ?? false, json_encode($filtered));
        $this->assertContains(['rel' => 'item', 'uri' => '/api/v3/pet/5', 'title' => 'Dog 2'], $filtered['result']['structuredContent']['links'] ?? [], json_encode($filtered['result']['structuredContent']['links'] ?? $filtered));
    }

    public function testStatelessHydraReadListsTheLinksOfTheLinkHeader(): void
    {
        $this->browser->disableReboot();
        $requested = [];
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(static function (string $method, string $url) use (&$requested): MockResponse {
            $requested[] = $url;

            return 'https://localhost/books/1' === $url ? CapturedResponse::mock('LinkHeaderNavigation/hydra-book') : new MockResponse('', ['http_code' => 404]);
        }, 'https://localhost'));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertSame('Hyperion', $read['result']['structuredContent']['resource']['name']);
        $this->assertSame([
            ['rel' => 'collection', 'uri' => '/books'],
            ['rel' => 'next', 'uri' => '/books/2', 'title' => 'Endymion'],
        ], $read['result']['structuredContent']['links'] ?? null, 'The documentation and the Mercure hub are not links to follow');
        $this->assertSame(['https://localhost/books/1', 'https://localhost/docs.jsonld'], $requested);
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function jsonApiUpstream(array &$calls, bool $described): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, $described): MockResponse {
            $calls[] = [$method, $url, $options];
            $host = ['http://example.com' => 'https://localhost'];
            $jsonApi = ['response_headers' => ['content-type' => 'application/vnd.api+json'] + ($described ? ['link' => ['</openapi.json>; rel="service-desc"']] : [])];
            $body = ['content' => ['application/vnd.api+json' => ['schema' => ['type' => 'object', 'required' => ['data'], 'properties' => ['data' => ['type' => 'object']]]]]];

            return match ([$method, $url]) {
                ['GET', 'https://localhost/articles'] => new MockResponse(CapturedResponse::body('JsonApiSpecExamples/articles', $host), $jsonApi),
                ['GET', 'https://localhost/articles/1'] => new MockResponse(CapturedResponse::body('JsonApiSpecExamples/article', $host), $jsonApi),
                ['GET', 'https://localhost/articles/404'] => new MockResponse(CapturedResponse::body('JsonApiSpecExamples/missing-article'), ['http_code' => 404] + $jsonApi),
                ['POST', 'https://localhost/articles'] => new MockResponse(CapturedResponse::body('JsonApiSpecExamples/article', $host), ['http_code' => 201] + $jsonApi),
                ['GET', 'https://localhost/openapi.json'] => new MockResponse(json_encode([
                    'openapi' => '3.1.0',
                    'paths' => [
                        '/articles' => ['get' => ['operationId' => 'listArticles'], 'post' => ['operationId' => 'createArticle', 'requestBody' => $body]],
                        '/articles/{id}' => ['get' => ['operationId' => 'getArticle'], 'patch' => ['operationId' => 'updateArticle', 'requestBody' => $body], 'delete' => ['operationId' => 'deleteArticle']],
                    ],
                ]), ['response_headers' => ['content-type' => 'application/json']]),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    public function testStatelessJsonApiMemberLinkOfACollectionIsFollowed(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->jsonApiUpstream($calls, described: false));

        $collection = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/articles']]);

        $this->assertArrayHasKey('result', $collection, json_encode($collection));
        $links = $collection['result']['structuredContent']['links'] ?? [];
        $this->assertSame([['rel' => 'item', 'uri' => 'https://localhost/articles/1']], array_values(array_filter($links, static fn (array $link): bool => 'item' === $link['rel'])), json_encode($collection));
        $this->assertContains(['rel' => 'next', 'uri' => 'https://localhost/articles?page[number]=2'], $links);
        $this->assertSame(['GET'], array_column($collection['result']['structuredContent']['operations'], 'method'));

        $member = $this->statelessRpc(2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => 'https://localhost/articles/1']]);

        $this->assertFalse($member['result']['isError'] ?? false, json_encode($member));
        $described = $member['result']['structuredContent'];
        $this->assertSame('JSON:API paints my bikeshed!', $described['resource']['data']['attributes']['title']);
        $this->assertContains(['rel' => 'related', 'uri' => 'https://localhost/articles/1/author', 'title' => 'author'], $described['links']);
        $this->assertSame(['GET'], array_column($described['operations'], 'method'), 'JSON:API alone says nothing of what the resource allows');
        $this->assertArrayNotHasKey('actions', $described);

        $refused = $this->statelessRpc(3, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/articles/1', 'method' => 'DELETE', 'payload' => new \stdClass()]]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertSame([], self::writes($calls));
    }

    public function testStatelessJsonApiDescribedByOpenApiTakesItsOperationsAndWritesItsMediaType(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->jsonApiUpstream($calls, described: true));

        $member = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/articles/1']]);

        $this->assertArrayHasKey('result', $member, json_encode($member));
        $described = $member['result']['structuredContent'];
        $this->assertSame(['GET', 'PATCH', 'DELETE'], array_column($described['operations'], 'method'));
        $this->assertContains(['rel' => 'related', 'uri' => 'https://localhost/articles/1/author', 'title' => 'author'], $described['links'], 'The JSON:API adapter read it, not the plain JSON one');

        $payload = ['data' => ['type' => 'articles', 'attributes' => ['title' => 'Rails is Omakase']]];
        $created = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/articles', 'method' => 'POST', 'payload' => $payload]]);

        $this->assertFalse($created['result']['isError'] ?? false, json_encode($created));
        $this->assertSame([['POST', 'https://localhost/articles']], self::writes($calls));
        $this->assertContains('Content-Type: application/vnd.api+json', end($calls)[2]['headers']);
        $this->assertSame($payload, json_decode(end($calls)[2]['body'], true));
    }

    public function testStatelessJsonApiErrorDocumentIsReported(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->jsonApiUpstream($calls, described: false));

        $missing = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/articles/404']]);

        $this->assertTrue($missing['result']['isError'] ?? false, json_encode($missing));
        $this->assertSame('Error fetching /articles/404: HTTP 404 from the API: Not Found: No article has the id 404.', $missing['result']['content'][0]['text']);
    }

    /**
     * Read-only, against the local API Platform demo with the jsonapi format enabled.
     */
    #[Group('live')]
    public function testStatelessJsonApiServedByApiPlatformIsNavigatedFromItsEntrypoint(): void
    {
        $_SERVER['UPSTREAM_ACCEPT'] = 'application/vnd.api+json';
        $this->browser->disableReboot();
        $read = fn (int $id, string $uri): array => $this->statelessRpc($id, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => $uri]]);

        $entrypoint = $read(1, '/');
        $this->assertFalse($entrypoint['result']['isError'] ?? false, json_encode($entrypoint));
        $this->assertContains(['rel' => 'book', 'uri' => 'https://localhost/books'], $entrypoint['result']['structuredContent']['links']);

        $collection = $read(2, 'https://localhost/books')['result']['structuredContent'];
        $this->assertContains(['rel' => 'next', 'uri' => '/books?page%5Bpage%5D=2'], $collection['links']);
        $this->assertSame(['GET'], array_column($collection['operations'], 'method'), 'The demo names no OpenAPI document in a Link header');
        $this->assertArrayNotHasKey('memberOperations', $collection);

        $members = array_values(array_filter($collection['links'], static fn (array $link): bool => 'item' === $link['rel']));
        $this->assertCount(\count($collection['resource']['data']), $members);
        $this->assertSame($collection['resource']['data'][0]['links']['self'], $members[0]['uri']);

        $member = $read(3, $members[0]['uri']);
        $this->assertFalse($member['result']['isError'] ?? false, json_encode($member));
        $book = $member['result']['structuredContent'];
        $this->assertSame($collection['resource']['data'][0]['attributes']['title'], $book['resource']['data']['attributes']['title']);
        $this->assertSame([['rel' => 'reviews', 'uri' => $members[0]['uri'] . '/reviews']], $book['links']);
        $this->assertSame(['GET'], array_column($book['operations'], 'method'));

        $page = $read(4, '/books?page%5Bpage%5D=2');
        $this->assertSame(2, $page['result']['structuredContent']['resource']['meta']['currentPage']);

        $missing = $read(5, '/books/00000000-0000-7000-8000-000000000000');
        $this->assertTrue($missing['result']['isError'] ?? false);
        $this->assertStringStartsWith('Error fetching /books/00000000-0000-7000-8000-000000000000: HTTP 404 from the API: ', $missing['result']['content'][0]['text']);
    }

    #[Group('live')]
    public function testStatelessJsonApiServedByApiPlatformTakesItsOperationsFromTheConfiguredOpenApiDocument(): void
    {
        $_SERVER['UPSTREAM_ACCEPT'] = 'application/vnd.api+json';
        $_SERVER['OPENAPI_DOCUMENT_URL'] = 'https://localhost/docs.jsonopenapi';
        $this->browser->disableReboot();
        $read = fn (int $id, string $uri): array => $this->statelessRpc($id, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => $uri]])['result']['structuredContent'];

        $collection = $read(1, '/books');
        $operations = $this->operationsByMethod($collection['operations']);
        $this->assertSame(['GET', 'POST'], array_keys($operations));
        $this->assertSame(['data'], array_keys($operations['POST']['inputSchema']['properties']), 'The JSON:API body, among the media types the operation accepts');
        $this->assertArrayHasKey('title', $operations['POST']['inputSchema']['properties']['data']['properties']['attributes']['properties']);

        $book = $read(2, $collection['resource']['data'][0]['links']['self']);
        $this->assertSame(['GET', 'PATCH', 'DELETE'], array_column($book['operations'], 'method'));
        $this->assertSame(['data'], array_keys($this->operationsByMethod($book['operations'])['PATCH']['inputSchema']['properties']));
        $this->assertContains(['rel' => 'reviews', 'uri' => $collection['resource']['data'][0]['links']['self'] . '/reviews'], $book['links']);
    }

    /**
     * A third-party OpenAPI 3.0 API replayed from captures: no links, the document comes from OPENAPI_DOCUMENT_URL.
     *
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function openApiWithoutLinksUpstream(array &$calls): MockHttpClient
    {
        $_SERVER['OPENAPI_DOCUMENT_URL'] = 'https://localhost/api/v3/openapi.json';

        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options];
            $capture = match ([$method, $url]) {
                ['GET', 'https://localhost/api/v3/openapi.json'] => 'document',
                ['GET', 'https://localhost/'] => 'html-root',
                ['POST', 'https://localhost/api/v3/pet'] => 'created-member',
                ['GET', 'https://localhost/api/v3/pet/findByStatus?status=sold'] => 'filtered-list',
                ['GET', 'https://localhost/api/v3/pet/findByStatus'] => 'filtered-list-bad-query',
                ['GET', 'https://localhost/api/v3/pet/1'] => 'member',
                ['POST', 'https://localhost/api/v3/pet/1?name=formname&status=pending'] => 'updated-through-query',
                ['DELETE', 'https://localhost/api/v3/pet/1'] => 'deleted-plain-text-as-json',
                ['GET', 'https://localhost/api/v3/pet/999999'], ['DELETE', 'https://localhost/api/v3/pet/999999'] => 'missing-member-plain-text-as-json',
                ['GET', 'https://localhost/api/v3/user/login?username=user1'] => 'read-plain-text-as-json',
                default => null,
            };

            $refused = ['GET', 'https://localhost/api/v3/pet'] === [$method, $url] ? 405 : 404;

            return null === $capture ? new MockResponse('', ['http_code' => $refused]) : CapturedResponse::mock("OpenApiWithoutLinks/{$capture}");
        }, 'https://localhost');
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $calls
     *
     * @return list<array{string, string}>
     */
    private static function writes(array $calls): array
    {
        return array_values(array_map(
            static fn (array $call): array => [$call[0], $call[1]],
            array_filter($calls, static fn (array $call): bool => !\in_array($call[0], ['GET', 'OPTIONS'], true)),
        ));
    }

    public function testStatelessOpenApiOperationOfAPathWithoutGetIsInvoked(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiWithoutLinksUpstream($calls));
        $payload = CapturedResponse::requestPayload('OpenApiWithoutLinks/created-member');

        $created = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet', 'method' => 'POST', 'payload' => $payload]]);

        $this->assertFalse($created['result']['isError'] ?? false, json_encode($created));
        $this->assertSame('fixture-cat', json_decode($this->extractText($created), true)['name']);
        $this->assertSame([['POST', 'https://localhost/api/v3/pet']], self::writes($calls));
        $this->assertSame($payload, json_decode(end($calls)[2]['body'], true));

        $entryPoint = $this->statelessRpc(2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/']]);
        $this->assertContains(['rel' => 'pet', 'uri' => '/api/v3/pet'], $entryPoint['result']['structuredContent']['links']);
    }

    public function testStatelessOpenApiReadRefusedByTheApiStillListsOperations(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiWithoutLinksUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/v3/pet/findByStatus']]);

        $this->assertFalse($read['result']['isError'] ?? false, json_encode($read));
        $described = $read['result']['structuredContent'];
        $this->assertNull($described['resource']);
        $this->assertSame(400, $described['upstream']['status']);
        $this->assertSame(['available', 'pending', 'sold'], $this->operationsByMethod($described['operations'])['GET']['inputSchema']['properties']['status']['enum']);

        $found = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/findByStatus', 'method' => 'GET', 'payload' => ['status' => 'sold']]]);

        $this->assertFalse($found['result']['isError'] ?? false, json_encode($found));
        $this->assertSame('sold', $found['result']['structuredContent']['resource'][0]['status']);

        $unknown = $this->statelessRpc(3, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/v3/kennel']]);

        $this->assertTrue($unknown['result']['isError'] ?? false, json_encode($unknown));
        $this->assertStringStartsWith('Error fetching /api/v3/kennel: HTTP 404 from the API: ', $this->extractText($unknown));
    }

    public function testStatelessOpenApiQueryParametersOfAWriteGoToTheQueryString(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiWithoutLinksUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/v3/pet/1']]);

        $this->assertSame(
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'status' => ['type' => 'string']], 'additionalProperties' => false],
            $this->operationsByMethod($read['result']['structuredContent']['operations'])['POST']['inputSchema'],
        );

        $updated = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/1', 'method' => 'POST', 'payload' => ['name' => 'formname', 'status' => 'pending']]]);

        $this->assertFalse($updated['result']['isError'] ?? false, json_encode($updated));
        $this->assertSame([['POST', 'https://localhost/api/v3/pet/1?name=formname&status=pending']], self::writes($calls));
        $this->assertSame('', end($calls)[2]['body'] ?? '');

        $rejected = $this->statelessRpc(3, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/1', 'method' => 'POST', 'payload' => ['colour' => 'black']]]);

        $this->assertStringContainsString('nothing was sent upstream', $this->extractText($rejected));
    }

    public function testStatelessOpenApiArrayQueryParametersFollowTheirDeclaredStyle(): void
    {
        $this->browser->disableReboot();
        $_SERVER['OPENAPI_DOCUMENT_URL'] = 'https://localhost/openapi.json';
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = [$method, $url];

            return match (true) {
                'https://localhost/openapi.json' === $url => CapturedResponse::mock('OpenApiQueryArrayStyles/document'),
                'DELETE' === $method => new MockResponse('', ['http_code' => 204]),
                default => CapturedResponse::mock('OpenApiQueryArrayStyles/tracks'),
            };
        }, 'https://localhost'));

        $listed = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/tracks', 'method' => 'GET', 'payload' => [
            'genre' => ['jazz', 'hard bop'], 'id' => [1, 2], 'tag' => ['live', 'trio'], 'mood' => ['calm', 'late'], 'limit' => 10,
        ]]]);
        $this->assertFalse($listed['result']['isError'] ?? false, json_encode($listed));
        $this->assertContains(['GET', 'https://localhost/tracks?genre=jazz&genre=hard%20bop&id=1,2&tag=live%20trio&mood=calm%7Clate&limit=10'], $calls);

        $deleted = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/tracks', 'method' => 'DELETE', 'payload' => ['id' => [1, 2]]]]);
        $this->assertFalse($deleted['result']['isError'] ?? false, json_encode($deleted));
        $this->assertContains(['DELETE', 'https://localhost/tracks?id=1,2'], $calls);
    }

    public function testStatelessOpenApiPlainTextLabelledAsJsonComesThrough(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->openApiWithoutLinksUpstream($calls));

        $deleted = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/1', 'method' => 'DELETE']]);

        $this->assertFalse($deleted['result']['isError'] ?? false, json_encode($deleted));
        $this->assertSame('Pet deleted', $this->extractText($deleted));

        $missing = $this->statelessRpc(2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/v3/pet/999999']]);

        $this->assertTrue($missing['result']['isError'] ?? false, json_encode($missing));
        $this->assertStringStartsWith('Error fetching /api/v3/pet/999999: HTTP 404 from the API: ', $this->extractText($missing));

        $refused = $this->statelessRpc(3, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/api/v3/pet/999999', 'method' => 'DELETE']]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertStringStartsWith('Could not read /api/v3/pet/999999 to resolve its operations: ', $this->extractText($refused));
        $this->assertNotContains(['DELETE', 'https://localhost/api/v3/pet/999999'], array_map(static fn (array $call): array => [$call[0], $call[1]], $calls));

        $text = $this->statelessRpc(4, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/api/v3/user/login?username=user1']]);

        $this->assertFalse($text['result']['isError'] ?? false, json_encode($text));
        $this->assertStringStartsWith('Logged in user session: ', $text['result']['structuredContent']['resource']);
    }

    /**
     * A third-party plain HAL API replayed from captures. The Allow headers are the ones its OPTIONS answered.
     *
     * @param list<array{string, string, array<string, mixed>}> $calls
     */
    private function halStateDependentLinksUpstream(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options];
            $origin = 'https://localhost';
            $captured = static fn (string $name): MockResponse => CapturedResponse::mock("HalStateDependentLinks/{$name}", ['http://127.0.0.1:18401' => $origin, 'http://spring-orders:8080' => $origin]);
            $allow = static fn (string $methods): MockResponse => new MockResponse('', ['response_headers' => ['allow' => $methods]]);

            return match ([$method, substr($url, \strlen($origin))]) {
                ['GET', '/orders/1'] => $captured('order-completed'),
                ['GET', '/orders/2'] => $captured('order-in-progress'),
                ['DELETE', '/orders/2/cancel'] => $captured('order-cancelled'),
                ['OPTIONS', '/orders'] => $allow('GET,HEAD,POST,OPTIONS'),
                ['OPTIONS', '/orders/1'], ['OPTIONS', '/orders/2'] => $allow('GET,HEAD,OPTIONS'),
                ['OPTIONS', '/orders/2/cancel'] => $allow('DELETE,OPTIONS'),
                ['OPTIONS', '/orders/2/complete'] => $allow('PUT,OPTIONS'),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    public function testStatelessHalLinkAllowingOneWriteMethodIsInvokedByItsRel(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->halStateDependentLinksUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/orders/2']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $described = $read['result']['structuredContent'];
        $this->assertSame('IN_PROGRESS', $described['resource']['status']);
        $this->assertSame(['cancel', 'complete'], array_column($described['actions'], 'action'));
        $this->assertSame([['rel' => 'orders', 'uri' => 'https://localhost/orders']], $described['links']);
        $this->assertSame([], self::writes($calls));

        $cancelled = $this->statelessRpc(2, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/orders/2', 'action' => 'cancel']]);

        $this->assertFalse($cancelled['result']['isError'] ?? false, json_encode($cancelled));
        $this->assertSame('CANCELLED', json_decode($this->extractText($cancelled), true)['status']);
        $this->assertSame([['DELETE', 'https://localhost/orders/2/cancel']], self::writes($calls));
    }

    public function testHalOptionsProbesCarryTheCallerUpstreamCredential(): void
    {
        $_SERVER['UPSTREAM_CREDENTIALS'] = json_encode(['gw-admin' => 'Bearer upstream-admin']);
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client.scoping', $this->halStateDependentLinksUpstream($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/orders/2']], authorization: 'Bearer gw-admin');

        $this->assertSame(['cancel', 'complete'], array_column($read['result']['structuredContent']['actions'] ?? [], 'action'), json_encode($read));
        $probes = array_filter($calls, static fn (array $call): bool => 'OPTIONS' === $call[0]);
        $this->assertNotSame([], $probes);
        foreach ($calls as [$method, $url, $options]) {
            $this->assertContains('Authorization: Bearer upstream-admin', $options['headers'], "{$method} {$url}");
        }
    }

    public function testStatelessHalLinkTheStateDoesNotOfferIsRefusedWithoutUpstreamWrite(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->halStateDependentLinksUpstream($calls));

        $refused = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/orders/1', 'action' => 'cancel']]);

        $this->assertTrue($refused['result']['isError'] ?? false, json_encode($refused));
        $this->assertSame('cancel is not an action /orders/1 offers right now. Available actions: none.', $this->extractText($refused));
        $this->assertSame([], self::writes($calls));
    }

    /**
     * @param list<array{string, string, ?string}> $calls
     */
    private function upstreamRecordingCredentials(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $authorization = null;
            foreach ($options['headers'] as $line) {
                if (str_starts_with(strtolower($line), 'authorization: ')) {
                    $authorization = substr($line, \strlen('authorization: '));
                }
            }
            $calls[] = [$method, $url, $authorization];

            return match ($url) {
                'https://localhost/books/1' => new MockResponse(json_encode([
                    '@context' => [
                        '@vocab' => 'https://localhost/credential-docs.jsonld#',
                        'potentialAction' => ['@id' => 'https://schema.org/potentialAction', '@context' => ['@vocab' => 'https://schema.org/']],
                    ],
                    '@id' => '/books/1',
                    '@type' => 'Book',
                    'status' => 'draft',
                    'potentialAction' => [[
                        '@type' => 'PublishAction',
                        'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/1/publication', 'httpMethod' => 'POST'],
                    ]],
                ]), ['response_headers' => ['link' => ['<https://localhost/credential-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]]),
                'https://localhost/books/1/publication' => new MockResponse('{"status":"published"}'),
                'https://localhost/credential-docs.jsonld' => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/credential-docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Book',
                        '@type' => 'Class',
                        'title' => 'Book',
                        'supportedOperation' => [['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook']],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    /**
     * @param list<array{string, string, ?string}> $calls
     */
    private function gatewayWithCredentials(array &$calls): void
    {
        $_SERVER['UPSTREAM_CREDENTIALS'] = json_encode(['gw-admin' => 'Bearer upstream-admin', 'gw-reader' => 'Bearer upstream-reader']);
        $this->browser->disableReboot();
        static::getContainer()->set('api_to_mcp.upstream_client.scoping', $this->upstreamRecordingCredentials($calls));
    }

    public function testStatelessReadSendsTheUpstreamCredentialMappedToTheGatewayToken(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']], authorization: 'Bearer gw-admin');

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertContains(['GET', 'https://localhost/books/1', 'Bearer upstream-admin'], $calls);
        $this->assertContains(['GET', 'https://localhost/credential-docs.jsonld', 'Bearer upstream-admin'], $calls);
        $this->assertSame(['Bearer upstream-admin'], array_values(array_unique(array_column($calls, 2))));
    }

    public function testStatelessInvocationSendsTheUpstreamCredentialOnTheDescribeAndOnTheWrite(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);

        $published = $this->statelessRpc(1, 'tools/call', ['name' => 'invoke_api_operation', 'arguments' => ['uri' => '/books/1', 'action' => 'publish', 'payload' => new \stdClass()]], authorization: 'Bearer gw-reader');

        $this->assertFalse($published['result']['isError'] ?? false, json_encode($published));
        $this->assertContains(['GET', 'https://localhost/books/1', 'Bearer upstream-reader'], $calls);
        $this->assertContains(['POST', 'https://localhost/books/1/publication', 'Bearer upstream-reader'], $calls);
        $this->assertSame(['Bearer upstream-reader'], array_values(array_unique(array_column($calls, 2))));
    }

    public function testUnknownGatewayTokenIsRefusedBeforeAnyUpstreamCall(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);

        $response = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']], authorization: 'Bearer gw-other');

        $this->assertArrayHasKey('unauthorized', $response);
        $this->assertSame(401, $this->browser->getResponse()->getStatusCode());
        $this->assertSame('Bearer', $this->browser->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertSame([], $calls);
    }

    public function testNonBearerAuthorizationIsRefusedWhenCredentialsAreConfigured(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);

        $response = $this->statelessRpc(1, 'tools/list', authorization: 'Basic Zm9vOmJhcg==');

        $this->assertArrayHasKey('unauthorized', $response);
        $this->assertSame([], $calls);
    }

    public function testAnonymousCallerSendsNoUpstreamAuthorization(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertNotSame([], $calls);
        $this->assertSame([null], array_values(array_unique(array_column($calls, 2))));
    }

    public function testLegacySessionOnlyServesTheGatewayTokenThatOpenedIt(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);
        $adminSession = $this->initializeSession(authorization: 'Bearer gw-admin');
        $anonymousSession = $this->initializeSession();

        $this->jsonRpc($adminSession, 1, 'tools/list', authorization: 'Bearer gw-reader');
        $this->assertSame(404, $this->browser->getResponse()->getStatusCode(), 'Another gateway token must not reach the session');

        $this->jsonRpc($adminSession, 2, 'tools/list');
        $this->assertSame(404, $this->browser->getResponse()->getStatusCode(), 'A caller without a token must not reach the session of a token');

        $this->jsonRpc($anonymousSession, 3, 'tools/list', authorization: 'Bearer gw-reader');
        $this->assertSame(404, $this->browser->getResponse()->getStatusCode(), 'A token must not reach the session opened without one');

        $listed = $this->jsonRpc($adminSession, 4, 'tools/list', authorization: 'Bearer gw-admin');
        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
        $this->assertArrayHasKey('result', $listed, json_encode($listed));
    }

    public function testApiDocumentationIsNotSharedBetweenCallers(): void
    {
        $calls = [];
        $this->gatewayWithCredentials($calls);
        foreach (['Bearer gw-admin', 'Bearer gw-reader', 'Bearer gw-admin'] as $id => $authorization) {
            $this->statelessRpc($id + 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']], authorization: $authorization);
        }

        $docsFetches = array_column(array_filter($calls, static fn (array $call): bool => 'https://localhost/credential-docs.jsonld' === $call[1]), 2);
        $this->assertSame(['Bearer upstream-admin', 'Bearer upstream-reader'], $docsFetches);
    }

    public function testCollectionSearchesAreNotSharedBetweenCallers(): void
    {
        $calls = [];
        $this->browser->disableReboot();
        $_SERVER['UPSTREAM_CREDENTIALS'] = json_encode(['gw-admin' => 'Bearer upstream-admin', 'gw-reader' => 'Bearer upstream-reader']);
        $upstreamCalls = [];
        $upstream = $this->bookReviewsUpstream($upstreamCalls);
        static::getContainer()->set('api_to_mcp.upstream_client.scoping', new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, $upstream): ResponseInterface {
            $authorization = null;
            foreach ($options['headers'] as $line) {
                if (str_starts_with(strtolower($line), 'authorization: ')) {
                    $authorization = substr($line, \strlen('authorization: '));
                }
            }
            $calls[] = [$method, $url, $authorization];

            return $upstream->request($method, $url);
        }, 'https://localhost'));

        foreach (['Bearer gw-admin', 'Bearer gw-reader', 'Bearer gw-admin'] as $id => $authorization) {
            $group = $this->statelessRpc($id + 1, 'groups/get', ['name' => 'book'], self::GROUPS, $authorization);
            $this->assertArrayHasKey('result', $group, json_encode($group));
        }

        $collectionFetches = array_column(array_filter($calls, static fn (array $call): bool => 'https://localhost/books' === $call[1]), 2);
        $this->assertSame(['Bearer upstream-admin', 'Bearer upstream-reader'], $collectionFetches);
    }

    public function testStatelessRequestsKeepWorkingWithoutAnyCredentialConfigured(): void
    {
        $calls = [];
        $this->browser->disableReboot();
        static::getContainer()->set('api_to_mcp.upstream_client.scoping', $this->upstreamRecordingCredentials($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']], authorization: 'Bearer anything');

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $this->assertSame([null], array_values(array_unique(array_column($calls, 2))));
    }

    public function testStatelessHalFormsReadSendsNoProbe(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->halFormsUpstream($calls));

        $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/hal/books/1']]);

        $this->assertSame(['GET'], array_column($calls, 0));
    }

    /**
     * @return list<string> the Accept header of the request the upstream received
     */
    private function acceptSentUpstream(): array
    {
        $this->browser->disableReboot();
        $accept = [];
        static::getContainer()->set('api_to_mcp.upstream_client.uri_template', new MockHttpClient(static function (string $method, string $url, array $options) use (&$accept): MockResponse {
            $accept = $options['normalized_headers']['accept'] ?? [];

            return new MockResponse('{"id":1}', ['response_headers' => ['content-type' => 'application/json']]);
        }, 'https://localhost'));

        $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']]);

        return $accept;
    }

    public function testUpstreamIsAskedForEveryFormatTheGatewayReadsWhenNoneIsConfigured(): void
    {
        $this->assertSame(
            ['Accept: application/ld+json, application/prs.hal-forms+json;q=0.9, application/hal+json;q=0.8, application/vnd.api+json;q=0.7, application/json;q=0.6, */*;q=0.1'],
            $this->acceptSentUpstream(),
        );
    }

    public function testConfiguredUpstreamAcceptIsSentAsIs(): void
    {
        $_SERVER['UPSTREAM_ACCEPT'] = 'application/prs.hal-forms+json, application/hal+json;q=0.9';

        $this->assertSame(['Accept: application/prs.hal-forms+json, application/hal+json;q=0.9'], $this->acceptSentUpstream());
    }

    public function testReadingAnotherOriginIsRejectedWithoutAnyRequest(): void
    {
        $this->browser->disableReboot();
        $requests = [];
        static::getContainer()->set('api_to_mcp.upstream_client.uri_template', new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse('{}');
        }, 'https://localhost'));

        $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);
        $this->assertSame(['https://localhost/books'], $requests, 'The guarded client wraps the upstream client.');

        $response = $this->statelessRpc(2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => 'http://169.254.169.254/latest/meta-data']]);

        $this->assertTrue($response['result']['isError'] ?? isset($response['error']), json_encode($response));
        // @phpstan-ignore method.alreadyNarrowedType (PHPStan does not see the writes of the closure that captured the variable by reference)
        $this->assertSame(['https://localhost/books'], $requests);
    }

    #[Group('live')]
    public function testStatelessInvocationRejectsInvalidPayloadWithoutUpstreamCall(): void
    {
        $before = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);
        $totalBefore = $before['result']['structuredContent']['resource']['hydra:totalItems'];

        $response = $this->statelessRpc(2, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => [
                'uri' => '/books',
                'method' => 'POST',
                'payload' => ['condition' => 'https://schema.org/NewCondition'],
            ],
        ]);

        $this->assertArrayHasKey('result', $response, json_encode($response));
        $this->assertTrue($response['result']['isError'] ?? false, 'Invalid payload must be a tool error');
        $this->assertStringContainsString('book', $this->extractText($response), 'Violation names the missing required property');

        $after = $this->statelessRpc(3, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);
        $this->assertSame($totalBefore, $after['result']['structuredContent']['resource']['hydra:totalItems'], 'No book was created upstream');
    }

    public function testStatelessPatchWithAnUndeclaredPropertyIsRejectedWithoutUpstreamCall(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithClosedPatchSchema($calls));

        $response = $this->statelessRpc(1, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => '/books/1', 'method' => 'PATCH', 'payload' => ['status' => 'published']],
        ]);

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response));
        $this->assertStringContainsString('Payload rejected', $this->extractText($response));
        $this->assertStringContainsString('nothing was sent upstream', $this->extractText($response));
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => 'PATCH' === $call[0]));
    }

    public function testStatelessPatchWithDeclaredPropertyIsForwarded(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithClosedPatchSchema($calls));

        $response = $this->statelessRpc(1, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => '/books/1', 'method' => 'PATCH', 'payload' => ['condition' => 'https://schema.org/NewCondition']],
        ]);

        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response));
        $this->assertContains(['PATCH', 'https://localhost/books/1'], $calls);
    }

    public function testStatelessPatchWithJsonLdKeywordIsForwarded(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithClosedPatchSchema($calls));

        $response = $this->statelessRpc(1, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => '/books/1', 'method' => 'PATCH', 'payload' => ['@id' => '/books/1', 'condition' => 'https://schema.org/NewCondition']],
        ]);

        $this->assertFalse($response['result']['isError'] ?? false, json_encode($response));
        $this->assertContains(['PATCH', 'https://localhost/books/1'], $calls);
    }

    public function testStatelessPatchWithAnInventedKeywordIsRejectedWithoutUpstreamCall(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithClosedPatchSchema($calls));

        $response = $this->statelessRpc(1, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => '/books/1', 'method' => 'PATCH', 'payload' => ['@status' => 'published']],
        ]);

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response));
        $this->assertStringContainsString('nothing was sent upstream', $response['result']['content'][0]['text']);
        $this->assertNotContains(['PATCH', 'https://localhost/books/1'], $calls);
    }

    public function testStatelessReadOfAMissingResourceReportsTheUpstreamStatus(): void
    {
        $this->browser->disableReboot();
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(new MockResponse('', ['http_code' => 404]), 'https://localhost'));

        $response = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/nowhere']]);

        $this->assertTrue($response['result']['isError'] ?? false, json_encode($response));
        $this->assertStringStartsWith('Error fetching /nowhere: HTTP 404 from the API: ', $response['result']['content'][0]['text']);
    }

    public function testStatelessReadShowsThePatchSchemaClosed(): void
    {
        $this->browser->disableReboot();
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->upstreamWithClosedPatchSchema($calls));

        $read = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/1']]);

        $this->assertArrayHasKey('result', $read, json_encode($read));
        $patch = $this->operationsByMethod($read['result']['structuredContent']['operations'])['PATCH'];
        $this->assertSame(['book', 'condition'], array_keys($patch['inputSchema']['properties']));
        $this->assertFalse($patch['inputSchema']['additionalProperties']);
        $this->assertSame([], $patch['inputSchema']['patternProperties']['^@(id|type|context)$']);
    }

    /**
     * @param list<array{string, string}> $calls
     */
    private function upstreamWithClosedPatchSchema(array &$calls): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url) use (&$calls): MockResponse {
            $calls[] = [$method, $url];
            $property = static fn (string $name): array => [
                '@type' => 'SupportedProperty',
                'property' => ['@id' => "#Book/{$name}", 'label' => $name],
                'title' => $name,
                'writeable' => true,
            ];

            return match ([$method, $url]) {
                ['GET', 'https://localhost/books/1'] => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'https://localhost/closed-schema-docs.jsonld#'],
                    '@id' => '/books/1',
                    '@type' => 'Book',
                    'status' => 'draft',
                ]), ['response_headers' => ['link' => ['<https://localhost/closed-schema-docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]]),
                ['PATCH', 'https://localhost/books/1'] => new MockResponse('{"@id":"/books/1"}'),
                ['GET', 'https://localhost/closed-schema-docs.jsonld'] => new MockResponse(json_encode([
                    '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
                    '@id' => '/closed-schema-docs.jsonld',
                    '@type' => 'ApiDocumentation',
                    'supportedClass' => [[
                        '@id' => '#Book',
                        '@type' => 'Class',
                        'title' => 'Book',
                        'supportedProperty' => [$property('book'), $property('condition')],
                        'supportedOperation' => [
                            ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook'],
                            ['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchBook', 'expects' => ['@id' => '#Book']],
                        ],
                    ]],
                ])),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    #[Group('live')]
    public function testStatelessInvocationUpdatesMember(): void
    {
        $collection = $this->statelessRpc(1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books?title=Hyperion']]);
        $member = $collection['result']['structuredContent']['resource']['hydra:member'][0];
        $originalCondition = $member['condition'];
        $target = 'https://schema.org/NewCondition' === $originalCondition ? 'https://schema.org/DamagedCondition' : 'https://schema.org/NewCondition';

        $patch = $this->statelessRpc(2, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => $member['@id'], 'method' => 'PATCH', 'payload' => ['condition' => $target]],
        ]);
        $this->assertFalse($patch['result']['isError'] ?? false, $this->extractText($patch));

        $read = $this->statelessRpc(3, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => $member['@id']]]);
        $this->assertSame($target, $read['result']['structuredContent']['resource']['condition']);
        $this->assertArrayHasKey('PATCH', $this->operationsByMethod($read['result']['structuredContent']['operations']), 'A member read lists its class-level operations');

        $this->statelessRpc(4, 'tools/call', [
            'name' => 'invoke_api_operation',
            'arguments' => ['uri' => $member['@id'], 'method' => 'PATCH', 'payload' => ['condition' => $originalCondition]],
        ]);
    }

    // =========================================================================
    // Test: Phase 1 — Entrypoint registers no tools
    // =========================================================================

    #[Group('live')]
    public function testPhase1EntrypointNoToolsRegistered(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $sid = $this->initializeSession();

        // Before any navigation: exactly 1 static tool
        $tools = $this->getToolsByName($sid, 1);
        $this->assertCount(1, $tools, 'Only read_api_resource before navigation');
        $this->assertArrayHasKey('read_api_resource', $tools);

        // Phase 1: navigate entrypoint
        $this->jsonRpc($sid, 2, 'tools/call', [
            'name' => 'read_api_resource',
            'arguments' => ['uri' => '/'],
        ]);

        // After entrypoint: still exactly 1 tool (no eager discovery)
        $tools = $this->getToolsByName($sid, 3);
        $this->assertCount(1, $tools, 'Still only read_api_resource after entrypoint (Phase 1)');
        $this->assertArrayHasKey('read_api_resource', $tools);
    }

    // =========================================================================
    // Test: Phase 2 — Collection visit discovers dynamic tools
    // =========================================================================

    #[Group('live')]
    public function testPhase2CollectionDiscoversDynamicTools(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $sid = $this->initializeSession();

        // Phase 1: entrypoint
        $this->jsonRpc($sid, 1, 'tools/call', [
            'name' => 'read_api_resource',
            'arguments' => ['uri' => '/'],
        ]);

        // Phase 2: collection visit — should return SSE with tools/list_changed notification
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_MCP_SESSION_ID' => $sid];
        $this->browser->request('POST', '/mcp', [], [], $headers, json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'read_api_resource',
                'arguments' => ['uri' => '/books'],
            ],
        ]));

        $body = $this->browser->getInternalResponse()->getContent();
        $this->assertStringContainsString('"method":"notifications\/tools\/list_changed"', $body, 'Clients only refetch tools/list on this notification');

        // tools/list should now have CRUD tools for books
        $tools = $this->getToolsByName($sid, 3);
        $this->assertArrayHasKey('read_api_resource', $tools, 'Static tool still present');
        $this->assertArrayHasKey('search_books', $tools, 'search_books discovered');

        // Check for at least some CRUD tools
        $bookTools = array_filter(array_keys($tools), static fn ($name) => str_contains($name, 'book'));
        $this->assertGreaterThanOrEqual(3, \count($bookTools), 'At least 3 book-related tools discovered');
    }

    // A FrankenPHP worker keeps the kernel between requests and only resets services; disableReboot() does the same.
    #[Group('live')]
    public function testDynamicToolsDoNotLeakAcrossSessionsInWorkerMode(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $this->browser->disableReboot();

        $first = $this->initializeSession();
        $this->discoverTools($first, '/books');
        $this->assertArrayHasKey('search_books', $this->getToolsByName($first, 1));

        $second = $this->initializeSession();
        $this->assertSame(['read_api_resource'], array_keys($this->getToolsByName($second, 2)));

        $call = $this->jsonRpc($second, 3, 'tools/call', ['name' => 'search_books', 'arguments' => ['title' => 'Hyperion']]);
        $this->assertTrue(isset($call['error']) || ($call['result']['isError'] ?? false), 'A tool discovered by another session must not run');

        $this->assertArrayHasKey('search_books', $this->getToolsByName($first, 4), 'The discovering session keeps its tools');
        $own = $this->jsonRpc($first, 5, 'tools/call', ['name' => 'search_books', 'arguments' => ['title' => 'Hyperion']]);
        $this->assertFalse($own['result']['isError'] ?? true);
        $this->assertStringContainsString('Hyperion', $this->extractText($own));
    }

    public function testDynamicReadOfAJsonArrayReturnsItWithoutDiscovery(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        static::getContainer()->set('api_to_mcp.upstream_client', new MockHttpClient(new MockResponse('["a","b"]', ['response_headers' => ['content-type' => 'application/json']]), 'https://localhost'));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $read = $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/tags']]);

        $this->assertFalse($read['result']['isError'] ?? true, json_encode($read));
        $this->assertSame('["a","b"]', $this->extractText($read));
    }

    public function testLinkBoundOperationTargetsTheGivenParent(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/']]);
        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/hyperion/reviews']]);
        $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/dune/reviews']]);

        $tools = $this->getToolsByName($sid, 4);
        $this->assertArrayHasKey('create_review', $tools);
        $schema = $tools['create_review']['inputSchema'];
        $this->assertArrayNotHasKey('uri', $schema['properties'], 'A link-bound tool takes its parent, not a target URI');
        $this->assertEqualsCanonicalizing(['book', 'body', 'rating'], $schema['required']);

        $created = $this->jsonRpc($sid, 5, 'tools/call', [
            'name' => 'create_review',
            'arguments' => ['book' => '/books/dune', 'body' => 'Spice must flow', 'rating' => 5],
        ]);
        $this->assertArrayNotHasKey('error', $created, json_encode($created));

        $posts = array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0]));
        $this->assertCount(1, $posts);
        $this->assertSame('https://localhost/books/dune/reviews', $posts[0][1]);
        $this->assertSame(['body' => 'Spice must flow', 'rating' => 5], json_decode($posts[0][2], true));
    }

    public function testEntrypointLinkMissingFromTheEntrypointIsNotBoundToTheVisitedCollection(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls, phantomEntrypointReview: true));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/']]);
        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/hyperion/reviews']]);
        $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/dune/reviews']]);

        $this->jsonRpc($sid, 4, 'tools/call', ['name' => 'post_review', 'arguments' => ['body' => 'Spice must flow', 'rating' => 5]]);

        $posts = array_column(array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0])), 1);
        $this->assertNotContains('https://localhost/books/hyperion/reviews', $posts, 'A review meant for Dune must not land on Hyperion');
    }

    public function testEntrypointLinkWithMemberAssertionIsDiscoveredFromTheCollection(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls, memberAssertion: true));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        $tools = $this->getToolsByName($sid, 1);
        $this->assertArrayHasKey('post_book', $tools);
        $this->assertArrayHasKey('get_book_collection', $tools);

        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'post_book', 'arguments' => ['title' => 'Ilium']]);

        $posts = array_column(array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0])), 1);
        $this->assertSame(['https://localhost/books'], $posts);
    }

    public function testLinkBoundOperationIsDiscoveredFromTheParentCollection(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        $tools = $this->getToolsByName($sid, 1);
        $this->assertArrayHasKey('post_book', $tools);
        $this->assertArrayNotHasKey('uri', $tools['post_book']['inputSchema']['properties'], 'An entrypoint link targets its fixed collection');
        $this->assertArrayHasKey('create_review', $tools);

        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'post_book', 'arguments' => ['title' => 'Ilium']]);
        $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'create_review', 'arguments' => ['book' => '/books/hyperion', 'body' => 'Shrike', 'rating' => 4]]);

        $posts = array_column(array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0])), 1);
        $this->assertSame(['https://localhost/books', 'https://localhost/books/hyperion/reviews'], $posts);
    }

    public function testSearchOnSubCollectionTakesTheCollection(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/hyperion/reviews']]);

        $tools = $this->getToolsByName($sid, 2);
        $this->assertArrayNotHasKey('collection', $tools['search_books']['inputSchema']['properties'], 'An entrypoint collection is searched as is');
        $this->assertContains('collection', $tools['search_reviews']['inputSchema']['required']);

        $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'search_reviews', 'arguments' => ['collection' => '/books/dune/reviews', 'rating' => '5']]);

        $this->assertSame(['GET', 'https://localhost/books/dune/reviews?rating=5'], \array_slice(end($calls), 0, 2));
    }

    public function testSearchArgumentsAreValidNamesAndMapBackToTemplateVariables(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        $properties = array_keys($this->getToolsByName($sid, 1)['search_books']['inputSchema']['properties']);
        $this->assertSame(['title', 'condition_list'], $properties);

        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'search_books', 'arguments' => ['condition_list' => 'x']]);

        $this->assertSame(['GET', 'https://localhost/books?condition[]=x'], \array_slice(end($calls), 0, 2));
    }

    public function testInlineOperationOnlyRunsOnResourcesThatAdvertisedIt(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books/hyperion']]);

        $tools = $this->getToolsByName($sid, 2);
        $this->assertContains('uri', $tools['lend_book']['inputSchema']['required']);

        $refused = $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'lend_book', 'arguments' => ['uri' => '/books/dune']]);
        $this->assertTrue(isset($refused['error']) || ($refused['result']['isError'] ?? false), 'Dune never advertised lend_book');

        $this->jsonRpc($sid, 4, 'tools/call', ['name' => 'lend_book', 'arguments' => ['uri' => '/books/hyperion']]);

        $posts = array_column(array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0])), 1);
        $this->assertSame(['https://localhost/books/hyperion'], $posts);
    }

    public function testUriArgumentIsIgnoredByToolsThatDoNotDeclareIt(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'post_book', 'arguments' => ['title' => 'Ilium', 'uri' => '/books/hyperion/reviews']]);

        $post = array_values(array_filter($calls, static fn (array $call): bool => 'POST' === $call[0]))[0];
        $this->assertSame('https://localhost/books', $post[1]);
        $this->assertSame(['title' => 'Ilium'], json_decode($post[2], true));
    }

    /**
     * API Platform documentation once a sub-resource is described on its parent's link: #Book/reviews carries
     * the collection operations. Earlier versions also listed #Entrypoint/review, absent from the entrypoint itself.
     *
     * @param list<array{0: string, 1: string, 2: string}> $calls
     */
    private function bookReviewsUpstream(array &$calls, bool $phantomEntrypointReview = false, bool $memberAssertion = false): MockHttpClient
    {
        $docsLink = ['response_headers' => ['link' => ['<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"']]];
        $book = static fn (string $id, string $title, array $extra = []): string => json_encode([
            '@context' => '/contexts/Book',
            '@id' => "/books/{$id}",
            '@type' => 'https://schema.org/Book',
            'title' => $title,
            'reviews' => "/books/{$id}/reviews",
        ] + $extra);
        $reviews = static fn (string $id): string => json_encode([
            '@context' => '/contexts/Review',
            '@id' => "/books/{$id}/reviews",
            '@type' => 'hydra:Collection',
            'hydra:totalItems' => 1,
            'hydra:member' => [[
                '@id' => "/books/{$id}/reviews/1",
                '@type' => 'https://schema.org/Review',
                'book' => "/books/{$id}",
                'body' => 'Great',
                'rating' => 5,
            ]],
            'hydra:search' => [
                '@type' => 'hydra:IriTemplate',
                'hydra:template' => "/books/{$id}/reviews{?rating}",
                'hydra:mapping' => [['@type' => 'IriTemplateMapping', 'variable' => 'rating', 'property' => 'rating', 'required' => false]],
            ],
        ]);

        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls, $docsLink, $book, $reviews, $phantomEntrypointReview, $memberAssertion): MockResponse {
            $calls[] = [$method, $url, $options['body'] ?? ''];

            if ('GET' !== $method) {
                return new MockResponse('{"@id":"/created"}', ['http_code' => 201]);
            }

            return match ($url) {
                'https://localhost/' => new MockResponse(json_encode([
                    '@context' => '/contexts/Entrypoint',
                    '@id' => '/',
                    '@type' => 'Entrypoint',
                    'book' => '/books',
                ]), $docsLink),
                'https://localhost/docs.jsonld' => new MockResponse(json_encode(self::bookReviewsDocs($phantomEntrypointReview, $memberAssertion))),
                'https://localhost/contexts/Entrypoint' => new MockResponse(json_encode(['@context' => [
                    '@vocab' => 'https://localhost/docs.jsonld#',
                    'hydra' => 'http://www.w3.org/ns/hydra/core#',
                    'book' => ['@id' => 'Entrypoint/book', '@type' => '@id'],
                ]])),
                'https://localhost/contexts/Book' => new MockResponse(json_encode(['@context' => [
                    '@vocab' => 'https://localhost/docs.jsonld#',
                    'hydra' => 'http://www.w3.org/ns/hydra/core#',
                    'title' => 'https://schema.org/name',
                    'reviews' => ['@id' => 'Book/reviews', '@type' => '@id'],
                ]])),
                'https://localhost/contexts/Review' => new MockResponse(json_encode(['@context' => [
                    '@vocab' => 'https://localhost/docs.jsonld#',
                    'hydra' => 'http://www.w3.org/ns/hydra/core#',
                    'book' => ['@id' => 'Review/book', '@type' => '@id'],
                    'body' => 'Review/body',
                    'rating' => 'Review/rating',
                ]])),
                'https://localhost/books' => new MockResponse(json_encode([
                    '@context' => '/contexts/Book',
                    '@id' => '/books',
                    '@type' => 'hydra:Collection',
                    'hydra:totalItems' => 0,
                    'hydra:member' => [],
                    'hydra:search' => [
                        '@type' => 'hydra:IriTemplate',
                        'hydra:template' => '/books{?title,condition[]}',
                        'hydra:mapping' => [
                            ['@type' => 'IriTemplateMapping', 'variable' => 'title', 'property' => 'title', 'required' => false],
                            ['@type' => 'IriTemplateMapping', 'variable' => 'condition[]', 'property' => 'condition', 'required' => false],
                        ],
                    ],
                ]), $docsLink),
                'https://localhost/books?condition[]=x' => new MockResponse(json_encode(['@id' => '/books', '@type' => 'hydra:Collection', 'hydra:member' => []]), $docsLink),
                'https://localhost/books/hyperion' => new MockResponse($book('hyperion', 'Hyperion', ['hydra:operation' => [
                    ['@type' => 'hydra:Operation', 'hydra:method' => 'POST', 'hydra:title' => 'lendBook'],
                ]]), $docsLink),
                'https://localhost/books/dune' => new MockResponse($book('dune', 'Dune'), $docsLink),
                'https://localhost/books/hyperion/reviews' => new MockResponse($reviews('hyperion'), $docsLink),
                'https://localhost/books/dune/reviews', 'https://localhost/books/dune/reviews?rating=5' => new MockResponse($reviews('dune'), $docsLink),
                default => new MockResponse('', ['http_code' => 404]),
            };
        }, 'https://localhost');
    }

    /**
     * @return array<string, mixed>
     */
    private static function bookReviewsDocs(bool $phantomEntrypointReview, bool $memberAssertion = false): array
    {
        $entrypointCollections = $phantomEntrypointReview ? ['Book', 'Review'] : ['Book'];
        $entrypointLink = static fn (string $class): array => [
            '@type' => 'SupportedProperty',
            'property' => [
                '@id' => '#Entrypoint/' . lcfirst($class),
                '@type' => 'Link',
                'domain' => '#Entrypoint',
                ...$memberAssertion ? [
                    'range' => 'hydra:Collection',
                    'hydra:memberAssertion' => ['property' => ['@id' => 'rdf:type'], 'hydra:object' => ['@id' => "https://schema.org/{$class}"]],
                ] : [
                    'range' => [
                        ['@id' => 'Collection'],
                        ['owl:equivalentClass' => ['owl:onProperty' => ['@id' => 'hydra:member'], 'owl:allValuesFrom' => ['@id' => "https://schema.org/{$class}"]]],
                    ],
                ],
                'supportedOperation' => [
                    ['@type' => 'Operation', 'method' => 'GET', 'title' => "get{$class}Collection"],
                    ['@type' => 'Operation', 'method' => 'POST', 'title' => "post{$class}", 'expects' => "https://schema.org/{$class}"],
                ],
            ],
            'title' => "get{$class}Collection",
            'readable' => true,
            'writeable' => false,
        ];
        $property = static fn (string $id, string $label, string $range): array => [
            '@type' => 'SupportedProperty',
            'property' => ['@id' => $id, '@type' => 'rdf:Property', 'label' => $label, 'range' => $range],
            'title' => $label,
            'required' => true,
            'readable' => true,
            'writeable' => true,
        ];

        return [
            '@context' => [
                '@vocab' => 'https://localhost/docs.jsonld#',
                'hydra' => 'http://www.w3.org/ns/hydra/core#',
                'rdf' => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'xsd' => 'http://www.w3.org/2001/XMLSchema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'supportedClass' => 'hydra:supportedClass',
                'supportedProperty' => 'hydra:supportedProperty',
                'supportedOperation' => 'hydra:supportedOperation',
                'property' => 'hydra:property',
                'title' => 'hydra:title',
                'description' => 'hydra:description',
                'method' => 'hydra:method',
                'required' => 'hydra:required',
                'readable' => 'hydra:readable',
                'writeable' => 'hydra:writeable',
                'expects' => ['@id' => 'hydra:expects', '@type' => '@id'],
                'entrypoint' => ['@id' => 'hydra:entrypoint', '@type' => '@id'],
                'Class' => 'hydra:Class',
                'Link' => 'hydra:Link',
                'Operation' => 'hydra:Operation',
                'SupportedProperty' => 'hydra:SupportedProperty',
                'Collection' => 'hydra:Collection',
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'hydra:ApiDocumentation',
            'entrypoint' => '/',
            'supportedClass' => [
                [
                    '@id' => 'https://schema.org/Book',
                    '@type' => 'Class',
                    'title' => 'Book',
                    'supportedProperty' => [
                        $property('https://schema.org/name', 'title', 'xsd:string'),
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/reviews',
                                '@type' => 'Link',
                                'domain' => 'https://schema.org/Book',
                                'label' => 'reviews',
                                'range' => 'https://schema.org/Review',
                                'supportedOperation' => [
                                    ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getReviewCollection', 'description' => 'Retrieves the reviews of a Book.'],
                                    ['@type' => 'Operation', 'method' => 'POST', 'title' => 'createReview', 'description' => 'Creates a Review of a Book.', 'expects' => 'https://schema.org/Review'],
                                ],
                            ],
                            'title' => 'reviews',
                            'required' => false,
                            'readable' => true,
                            'writeable' => false,
                        ],
                    ],
                    'supportedOperation' => [
                        ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getBook'],
                        ['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchBook', 'expects' => 'https://schema.org/Book'],
                        ['@type' => 'Operation', 'method' => 'DELETE', 'title' => 'deleteBook'],
                    ],
                ],
                [
                    '@id' => 'https://schema.org/Review',
                    '@type' => 'Class',
                    'title' => 'Review',
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => ['@id' => '#Review/book', '@type' => 'Link', 'domain' => 'https://schema.org/Review', 'label' => 'book', 'range' => 'https://schema.org/Book'],
                            'title' => 'book',
                            'required' => true,
                            'readable' => true,
                            'writeable' => false,
                        ],
                        $property('#Review/body', 'body', 'xsd:string'),
                        $property('#Review/rating', 'rating', 'xsd:integer'),
                    ],
                    'supportedOperation' => [
                        ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getReview'],
                        ['@type' => 'Operation', 'method' => 'DELETE', 'title' => 'deleteReview'],
                    ],
                ],
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => array_map($entrypointLink, $entrypointCollections),
                ],
            ],
        ];
    }

    private const array GROUPS = ['extensions' => ['io.modelcontextprotocol/groups' => []]];

    private function initializeGroupsSession(): string
    {
        return $this->initializeSession(['extensions' => ['io.modelcontextprotocol/groups' => new \stdClass()]]);
    }

    public function testGroupsExtensionIsAdvertised(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));

        $this->initializeGroupsSession();

        $this->assertArrayHasKey('io.modelcontextprotocol/groups', $this->lastInitializeResult['capabilities']['extensions'] ?? []);
    }

    public function testGroupsListHasOneGroupPerClass(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();
        $groups = $this->jsonRpc($sid, 1, 'groups/list', ['_meta' => ['io.modelcontextprotocol/clientCapabilities' => self::GROUPS]]);

        $this->assertArrayHasKey('result', $groups, json_encode($groups));
        $this->assertSame(['book', 'review'], array_column($groups['result']['groups'], 'name'));
        foreach ($groups['result']['groups'] as $group) {
            $this->assertNotSame('', $group['description']);
            $this->assertArrayNotHasKey('tools', $group, 'A list entry never carries its contents');
        }
    }

    public function testGroupsToolListOnlyHoldsTheReadTool(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();
        $this->assertSame(['read_api_resource'], array_keys($this->getToolsByName($sid, 1)));

        $this->discoverTools($sid, '/books');
        $this->assertSame(['read_api_resource'], array_keys($this->getToolsByName($sid, 2)), 'Scoped tools never reach tools/list');
        $this->assertSame([], array_filter($this->lastSseMessages, static fn (array $message): bool => 'notifications/tools/list_changed' === ($message['method'] ?? null)));
    }

    public function testGroupGetReturnsTheTypedToolsOfTheClass(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();
        $book = $this->jsonRpc($sid, 1, 'groups/get', ['name' => 'book']);
        $review = $this->jsonRpc($sid, 2, 'groups/get', ['name' => 'review']);

        $this->assertArrayHasKey('result', $book, json_encode($book));
        $bookTools = array_column($book['result']['tools'], null, 'name');
        $this->assertEqualsCanonicalizing(
            ['get_book_collection', 'post_book', 'get_book', 'patch_book', 'delete_book', 'get_review_collection', 'create_review', 'search_books'],
            array_keys($bookTools),
        );
        $this->assertArrayNotHasKey('uri', $bookTools['post_book']['inputSchema']['properties'], 'An entrypoint link targets its fixed collection');
        $this->assertContains('uri', $bookTools['patch_book']['inputSchema']['required']);

        $reviewTools = array_column($review['result']['tools'], null, 'name');
        $this->assertEqualsCanonicalizing(['get_review', 'delete_review', 'get_review_collection', 'create_review'], array_keys($reviewTools));
        $this->assertSame($bookTools['create_review'], $reviewTools['create_review'], 'A tool in several groups has one definition');
    }

    public function testUnknownGroupIsNotFound(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();
        $response = $this->jsonRpc($sid, 1, 'groups/get', ['name' => 'author']);

        $this->assertSame(-32002, $response['error']['code'] ?? null, json_encode($response));
    }

    public function testScopedToolRunsWithoutLoadingItsGroup(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'post_book', 'arguments' => ['title' => 'Ilium']]);
        $created = $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'create_review', 'arguments' => ['book' => '/books/dune', 'body' => 'Spice', 'rating' => 5]]);
        $this->assertArrayNotHasKey('error', $created, json_encode($created));
        $this->jsonRpc($sid, 3, 'tools/call', ['name' => 'search_books', 'arguments' => ['title' => 'Dune']]);

        $writes = array_map(static fn (array $call): array => \array_slice($call, 0, 2), array_values(array_filter($calls, static fn (array $call): bool => 'GET' !== $call[0])));
        $this->assertSame([['POST', 'https://localhost/books'], ['POST', 'https://localhost/books/dune/reviews']], $writes);
        $this->assertSame(['GET', 'https://localhost/books?title=Dune'], \array_slice(end($calls), 0, 2));
    }

    public function testStatelessRequestDeclaringGroupsGetsTheGroupedView(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        $this->browser->disableReboot();

        $tools = $this->statelessRpc(1, 'tools/list', [], self::GROUPS);
        $this->assertSame(['read_api_resource'], array_column($tools['result']['tools'] ?? [], 'name'), json_encode($tools));

        $groups = $this->statelessRpc(2, 'groups/list', [], self::GROUPS);
        $this->assertSame(['book', 'review'], array_column($groups['result']['groups'] ?? [], 'name'), json_encode($groups));

        $this->assertSame(['invoke_api_operation', 'read_api_resource'], $this->statelessToolNames(3), 'Without the extension the static view is unchanged');
    }

    public function testGroupsToolListIsUnchanged(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();

        $sid = $this->initializeGroupsSession();

        $this->assertSame(['read_api_resource'], array_keys($this->getToolsByName($sid, 1)));
    }

    public function testFlatModeListsEveryGroupToolUpFront(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();

        $groupsSid = $this->initializeGroupsSession();
        $expected = [];
        foreach (['book', 'review'] as $i => $group) {
            foreach ($this->jsonRpc($groupsSid, $i + 1, 'groups/get', ['name' => $group])['result']['tools'] as $tool) {
                $expected[$tool['name']] ??= $tool;
            }
        }

        $sid = $this->initializeSession();
        $listed = $this->jsonRpc($sid, 10, 'tools/list')['result']['tools'] ?? [];

        $names = array_column($listed, 'name');
        $this->assertSame(['read_api_resource', ...array_keys($expected)], $names);
        $this->assertSame(array_values($expected), \array_slice($listed, 1));
        $this->assertNotContains('invoke_api_operation', $names);

        $this->discoverTools($sid, '/books');
        $this->assertSame($names, array_column($this->jsonRpc($sid, 11, 'tools/list')['result']['tools'] ?? [], 'name'), 'Reading never changes the list');
        $this->assertSame([], array_filter($this->lastSseMessages, static fn (array $message): bool => 'notifications/tools/list_changed' === ($message['method'] ?? null)));
    }

    public function testFlatModeToolListDoesNotRefetchCollectionsOnTheNextRequest(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();
        static::getContainer()->get('cache.app')->clear();

        $sid = $this->initializeSession();
        $first = $this->jsonRpc($sid, 1, 'tools/list')['result']['tools'] ?? [];
        $this->assertContains('https://localhost/books', array_column($calls, 1));

        $calls = [];
        $second = $this->jsonRpc($sid, 2, 'tools/list')['result']['tools'] ?? [];

        $this->assertSame($first, $second);
        $this->assertNotContains('https://localhost/books', array_column($calls, 1));
    }

    public function testFlatModeSearchCallDoesNotRefetchCollections(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();
        static::getContainer()->get('cache.app')->clear();

        $sid = $this->initializeSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'search_books', 'arguments' => ['title' => 'Dune']]);

        $calls = [];
        $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'search_books', 'arguments' => ['title' => 'Dune']]);

        $urls = array_column($calls, 1);
        $this->assertContains('https://localhost/books?title=Dune', $urls);
        $this->assertNotContains('https://localhost/books', $urls);
    }

    public function testStatelessRequestGetsTheFlatViewWhenConfigured(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $sessionNames = array_column($this->jsonRpc($sid, 1, 'tools/list')['result']['tools'] ?? [], 'name');
        sort($sessionNames);

        $this->assertSame($sessionNames, $this->statelessToolNames(2));

        $created = $this->statelessRpc(3, 'tools/call', ['name' => 'create_review', 'arguments' => ['book' => '/books/dune', 'body' => 'Spice', 'rating' => 5]]);
        $this->assertArrayNotHasKey('error', $created, json_encode($created));
        $this->assertContains(['POST', 'https://localhost/books/dune/reviews'], array_map(static fn (array $call): array => \array_slice($call, 0, 2), $calls));
    }

    public function testFlatModeToolsRunLikeGroupTools(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'post_book', 'arguments' => ['title' => 'Ilium']]);
        $created = $this->jsonRpc($sid, 2, 'tools/call', ['name' => 'create_review', 'arguments' => ['book' => '/books/dune', 'body' => 'Spice', 'rating' => 5]]);
        $this->assertArrayNotHasKey('error', $created, json_encode($created));

        $writes = array_map(static fn (array $call): array => \array_slice($call, 0, 2), array_values(array_filter($calls, static fn (array $call): bool => 'GET' !== $call[0])));
        $this->assertSame([['POST', 'https://localhost/books'], ['POST', 'https://localhost/books/dune/reviews']], $writes);
    }

    public function testFlatModeReadReturnsRawContentWithoutDiscovery(): void
    {
        $calls = [];
        static::getContainer()->set('api_to_mcp.upstream_client', $this->bookReviewsUpstream($calls));
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));
        $this->browser->disableReboot();

        $sid = $this->initializeSession();
        $calls = [];
        $read = $this->jsonRpc($sid, 1, 'tools/call', ['name' => 'read_api_resource', 'arguments' => ['uri' => '/books']]);

        $this->assertArrayNotHasKey('error', $read, json_encode($read));
        $this->assertSame([], array_filter($this->lastSseMessages, static fn (array $message): bool => 'notifications/tools/list_changed' === ($message['method'] ?? null)));
        // @phpstan-ignore method.alreadyNarrowedType (PHPStan does not see the writes of the closure that captured the variable by reference)
        $this->assertSame([], array_filter($calls, static fn (array $call): bool => str_contains($call[1], 'docs.jsonld')), 'No docs fetch for a plain read');
        $this->assertNotContains('https://localhost/', array_column($calls, 1), 'No entrypoint fetch to route a registered tool');
    }

    public function testFlatModeInitializeHasNoInstructions(): void
    {
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Flat));

        $this->assertSame('', $this->initializeInstructions());
    }

    public function testDynamicModeInitializeDescribesTypedTools(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $instructions = $this->initializeInstructions();

        $this->assertStringContainsString('New tools (create, read, update, delete, search) appear automatically', $instructions);
        $this->assertStringNotContainsString('invoke_api_operation', $instructions);
    }

    public function testStaticLegacyModeInitializeDescribesInvokeApiOperation(): void
    {
        static::getContainer()->set(DiscoveryModeResolver::class, new DiscoveryModeResolver(DiscoveryMode::Static));

        $instructions = $this->initializeInstructions();

        $this->assertStringContainsString('invoke_api_operation', $instructions);
        $this->assertStringNotContainsString('appear automatically', $instructions);
    }

    public function testDiscoverDescribesInvokeApiOperation(): void
    {
        $instructions = $this->statelessRpc(1, 'server/discover')['result']['instructions'] ?? '';

        $this->assertStringContainsString('invoke_api_operation', $instructions);
        $this->assertStringNotContainsString('appear automatically', $instructions);
    }

    public function testStaticToolDefinitionsNameNoUpstreamFormat(): void
    {
        $tools = array_column($this->statelessRpc(1, 'tools/list')['result']['tools'] ?? [], null, 'name');

        $this->assertSame(['invoke_api_operation', 'read_api_resource'], array_keys($tools));
        foreach ($tools as $name => $tool) {
            $this->assertDoesNotMatchRegularExpression('/hydra|json-?ld|@id/i', json_encode($tool), "{$name} serves HAL and OpenAPI upstreams too");
        }
    }

    private function initializeInstructions(): string
    {
        $this->browser->request('POST', '/mcp', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'id' => 0,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
            ],
        ]));

        return json_decode($this->browser->getResponse()->getContent(), true)['result']['instructions'] ?? '';
    }

    // =========================================================================
    // Test: T4.1 — Collection discovery via entrypoint
    // =========================================================================

    #[Group('live')]
    public function testT41CollectionDiscovery(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $sid = $this->initializeSession();

        // Read entrypoint
        $response = $this->jsonRpc($sid, 1, 'tools/call', [
            'name' => 'read_api_resource',
            'arguments' => ['uri' => '/'],
        ]);

        $text = $this->extractText($response);
        $this->assertStringContainsString('book', $text, 'Entrypoint mentions books collection');
        $this->assertStringContainsString('parchment', $text, 'Entrypoint mentions parchments collection');
        $this->assertStringContainsString('bookmark', $text, 'Entrypoint mentions bookmarks collection');
    }

    // =========================================================================
    // Test: T2.2 — Delete mutation
    // =========================================================================

    #[Group('live')]
    public function testT22DeleteMutation(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        // Verify delete_book tool exists
        $tools = $this->getToolsByName($sid, 1);
        $this->assertArrayHasKey('delete_book', $tools, 'delete_book tool must exist');

        // Search for the target book
        $searchResult = $this->jsonRpc($sid, 2, 'tools/call', [
            'name' => 'search_books',
            'arguments' => ['title' => 'Dragons of Deltora'],
        ]);
        $searchText = $this->extractText($searchResult);
        $searchData = json_decode($searchText, true);

        $this->assertNotNull($searchData, 'Search result must be valid JSON');
        $this->assertGreaterThanOrEqual(1, $searchData['hydra:totalItems'] ?? 0, 'Book "Dragons of Deltora" must exist before delete');

        // Extract the book URI from the first member
        $bookUri = $searchData['hydra:member'][0]['@id'] ?? null;
        $this->assertNotNull($bookUri, 'Book URI must be present in search results');

        // Delete the book
        $deleteResult = $this->jsonRpc($sid, 3, 'tools/call', [
            'name' => 'delete_book',
            'arguments' => ['uri' => $bookUri],
        ]);
        // DELETE should not return an error
        $this->assertArrayNotHasKey('error', $deleteResult, 'delete_book must not return an error');

        // Verify deletion
        $verifyResult = $this->jsonRpc($sid, 4, 'tools/call', [
            'name' => 'search_books',
            'arguments' => ['title' => 'Dragons of Deltora'],
        ]);
        $verifyText = $this->extractText($verifyResult);
        $verifyData = json_decode($verifyText, true);
        $this->assertSame(0, $verifyData['hydra:totalItems'] ?? -1, 'Book must be deleted (totalItems = 0)');

        // Teardown: re-create the book to keep fixtures clean
        $this->jsonRpc($sid, 5, 'tools/call', [
            'name' => 'post_book',
            'arguments' => [
                'book' => '/books/OL25910297M',
                'condition' => 'https://schema.org/UsedCondition',
            ],
        ]);
    }

    // =========================================================================
    // Test: T2.3 — Update mutation
    // =========================================================================

    #[Group('live')]
    public function testT23UpdateMutation(): void
    {
        $this->useLegacyDiscoveryMode('dynamic');
        $sid = $this->initializeSession();
        $this->discoverTools($sid, '/books');

        // Verify patch_book tool exists
        $tools = $this->getToolsByName($sid, 1);
        $this->assertArrayHasKey('patch_book', $tools, 'patch_book tool must exist');

        // Search for Hyperion
        $searchResult = $this->jsonRpc($sid, 2, 'tools/call', [
            'name' => 'search_books',
            'arguments' => ['title' => 'Hyperion'],
        ]);
        $searchText = $this->extractText($searchResult);
        $searchData = json_decode($searchText, true);

        $this->assertNotNull($searchData, 'Search result must be valid JSON');
        $this->assertGreaterThanOrEqual(1, $searchData['hydra:totalItems'] ?? 0, 'Book "Hyperion" must exist');

        $bookUri = $searchData['hydra:member'][0]['@id'] ?? null;
        $this->assertNotNull($bookUri, 'Book URI must be present');

        // Save original condition for teardown
        $originalCondition = $searchData['hydra:member'][0]['condition'] ?? null;

        // Update condition
        $patchResult = $this->jsonRpc($sid, 3, 'tools/call', [
            'name' => 'patch_book',
            'arguments' => [
                'uri' => $bookUri,
                'condition' => 'https://schema.org/NewCondition',
            ],
        ]);
        $this->assertArrayNotHasKey('error', $patchResult, 'patch_book must not return an error: ' . json_encode($patchResult['error'] ?? null));

        // Verify update
        $verifyResult = $this->jsonRpc($sid, 4, 'tools/call', [
            'name' => 'search_books',
            'arguments' => ['title' => 'Hyperion'],
        ]);
        $verifyText = $this->extractText($verifyResult);
        $verifyData = json_decode($verifyText, true);

        $memberCondition = $verifyData['hydra:member'][0]['condition'] ?? '';
        $this->assertStringContainsString('NewCondition', $memberCondition, 'Condition must be updated to NewCondition');

        // Teardown: restore original condition
        if (null !== $originalCondition) {
            $this->jsonRpc($sid, 5, 'tools/call', [
                'name' => 'patch_book',
                'arguments' => [
                    'uri' => $bookUri,
                    'condition' => $originalCondition,
                ],
            ]);
        }
    }
}
