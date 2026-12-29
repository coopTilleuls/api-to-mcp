<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use ApiToMcp\Mcp\HydraResponseParser;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\RequestStack;

class HydraResponseParserTest extends TestCase
{
    private Expander $expander;
    private HydraResponseParser $parser;

    protected function setUp(): void
    {
        $mockClient = new MockHttpClient();
        $loader = new HttpClientDocumentLoader($mockClient, new ArrayAdapter(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')));
        $this->expander = new Expander($loader);
        $this->parser = new HydraResponseParser();
    }

    public function testBodyOperationsWithDeclaredPropertiesCloseTheSchemaToUnknownFields(): void
    {
        $operations = $this->describeInvoiceOperations();

        $patch = json_decode(json_encode($operations['PATCH']->inputSchema), true);
        $this->assertSame(['number'], array_keys($patch['properties']));
        $this->assertFalse($patch['additionalProperties']);
        $this->assertSame(['^@(id|type|context)$' => []], $patch['patternProperties']);
        $this->assertStringContainsString('"patternProperties":{"^@(id|type|context)$":{}}', json_encode($operations['PATCH']->inputSchema));
    }

    public function testBodyOperationWithoutDeclaredPropertyStaysOpen(): void
    {
        $operations = $this->describeInvoiceOperations();

        $this->assertSame(['type' => 'object', 'properties' => []], json_decode(json_encode($operations['PUT']->inputSchema), true));
    }

    public function testGetAndDeleteSchemasStayOpen(): void
    {
        $operations = $this->describeInvoiceOperations();

        foreach (['GET', 'DELETE'] as $method) {
            $this->assertSame(['type' => 'object', 'properties' => []], json_decode(json_encode($operations[$method]->inputSchema), true));
        }
    }

    /**
     * @return array<string, OperationDescription>
     */
    private function describeInvoiceOperations(): array
    {
        $docs = $this->expander->expand(json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => 'https://localhost/#Invoice',
                    '@type' => 'Class',
                    'title' => 'Invoice',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => ['@id' => '#Invoice/number', 'label' => 'number'],
                        'title' => 'number',
                        'writeable' => true,
                    ]],
                    'supportedOperation' => [
                        ['@type' => 'Operation', 'method' => 'GET', 'title' => 'getInvoice'],
                        ['@type' => 'Operation', 'method' => 'PATCH', 'title' => 'patchInvoice'],
                        ['@type' => 'Operation', 'method' => 'DELETE', 'title' => 'deleteInvoice'],
                    ],
                ],
                [
                    '@id' => 'https://localhost/#Undocumented',
                    '@type' => 'Class',
                    'title' => 'Undocumented',
                    'supportedOperation' => [['@type' => 'Operation', 'method' => 'PUT', 'title' => 'putUndocumented']],
                ],
            ],
        ])), 'https://localhost/');

        $invoice = $this->parser->describeClassOperations($this->parser->index($docs), ['https://localhost/#Invoice']);
        $undocumented = $this->parser->describeClassOperations($this->parser->index($docs), ['https://localhost/#Undocumented']);

        return array_column([...$invoice['member'], ...$undocumented['member']], null, 'method');
    }

    public function testExtractClassOperations(): void
    {
        $docsJsonLd = json_decode(json_encode([
            '@context' => [
                '@vocab' => 'http://www.w3.org/ns/hydra/core#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'expects' => ['@id' => 'expects', '@type' => '@id'],
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Entrypoint/book',
                                '@type' => 'Link',
                                'label' => 'book',
                                'range' => [
                                    ['@id' => 'Collection'],
                                    ['owl:equivalentClass' => ['owl:allValuesFrom' => ['@id' => '#Book']]],
                                ],
                                'supportedOperation' => [
                                    [
                                        '@type' => ['Operation'],
                                        'method' => 'POST',
                                        'title' => 'postBook',
                                        'description' => 'Creates a Book resource.',
                                        'expects' => '#Book',
                                    ],
                                ],
                            ],
                            'title' => 'book',
                            'readable' => true,
                            'writeable' => false,
                        ],
                    ],
                ],
                [
                    '@id' => '#Book',
                    '@type' => 'Class',
                    'title' => 'Book',
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/title',
                                'range' => 'http://www.w3.org/2001/XMLSchema#string',
                                'label' => 'title',
                            ],
                            'title' => 'title',
                            'readable' => true,
                            'writeable' => true,
                            'required' => true,
                        ],
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/author',
                                'range' => 'http://www.w3.org/2001/XMLSchema#string',
                                'label' => 'author',
                            ],
                            'title' => 'author',
                            'readable' => true,
                            'writeable' => true,
                        ],
                    ],
                ],
            ],
        ]));

        $expandedDocs = $this->expander->expand($docsJsonLd, 'https://localhost/');

        // Extract operations for the Book class from expanded docs
        $affordances = $this->parser->extractClassOperations($this->parser->index($expandedDocs), 'https://localhost/#Book', ['book' => '/admin/books']);

        // Should find the POST operation from Entrypoint's supportedProperty
        // Tool name comes from hydra:title ("postBook" → "post_book"), not from HTTP method
        $postAffordances = array_filter($affordances, static fn ($a) => 'post_book' === $a->name);
        $this->assertNotEmpty($postAffordances);

        $postBook = reset($postAffordances);
        $this->assertSame('POST', $postBook->method);
        $this->assertSame('/admin/books', $postBook->uri);
        $this->assertSame('Creates a Book resource.', $postBook->description);

        // Input schema should have typed properties
        $schema = $postBook->inputSchema;
        $this->assertSame('object', $schema['type']);
        $this->assertArrayHasKey('title', $schema['properties']);
        $this->assertArrayHasKey('author', $schema['properties']);
        $this->assertSame('string', $schema['properties']['title']['type']);
        $this->assertContains('title', $schema['required']);
    }

    public function testExtractSearchAffordance(): void
    {
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/books',
            '@type' => 'Collection',
            'search' => [
                '@type' => 'IriTemplate',
                'template' => '/books{?title,author}',
                'mapping' => [
                    ['@type' => 'IriTemplateMapping', 'variable' => 'title', 'property' => 'title'],
                    ['@type' => 'IriTemplateMapping', 'variable' => 'author', 'property' => 'author'],
                ],
            ],
        ]));

        $expanded = $this->expander->expand($compactJsonLd, 'https://localhost/');
        $affordances = $this->parser->extractAffordances($expanded, $compactJsonLd, ['book' => '/books']);

        $this->assertCount(1, $affordances);

        $search = $affordances[0];
        $this->assertSame('search_books', $search->name);
        $this->assertSame('search', $search->type);
        $this->assertSame('/books', $search->uri);
        $this->assertSame(['title' => 'title', 'author' => 'author'], $search->paramNames);

        $schema = $search->inputSchema;
        $this->assertArrayHasKey('title', $schema['properties']);
        $this->assertArrayHasKey('author', $schema['properties']);
    }

    public function testEmptyDocsReturnsNoAffordances(): void
    {
        $docs = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
        ]));

        $expanded = $this->expander->expand($docs, 'https://localhost/');
        $affordances = $this->parser->extractClassOperations($this->parser->index($expanded), 'https://localhost/#Book', []);

        $this->assertSame([], $affordances);
    }

    public function testGetOperationsRegistered(): void
    {
        $docsJsonLd = json_decode(json_encode([
            '@context' => [
                '@vocab' => 'http://www.w3.org/ns/hydra/core#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'expects' => ['@id' => 'expects', '@type' => '@id'],
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Entrypoint/book',
                                'label' => 'book',
                                'range' => [['@id' => 'Collection']],
                                'supportedOperation' => [
                                    ['@type' => 'Operation', 'method' => 'GET', 'title' => 'Retrieves books'],
                                ],
                            ],
                            'title' => 'book',
                        ],
                    ],
                ],
            ],
        ]));

        $expanded = $this->expander->expand($docsJsonLd, 'https://localhost/');
        // GET operations should now be registered as read_ tools
        $affordances = $this->parser->extractClassOperations($this->parser->index($expanded), 'https://localhost/#Book', ['book' => '/books']);

        // The Entrypoint property targets Collection (no owl:allValuesFrom → #Book match),
        // so no affordances are extracted for #Book from this minimal docs
        $this->assertSame([], $affordances);
    }

    /**
     * Full CRUD discovery: validates that all operation schemas are correct.
     *
     * - POST: writable properties as schema fields, required fields enforced
     * - GET (item): only uri, no body properties
     * - PATCH: writable properties but none required (partial update)
     * - DELETE: only uri, no body properties
     * - GET (collection): no properties at all
     */
    public function testFullCrudOperationSchemas(): void
    {
        $docsJsonLd = json_decode(json_encode([
            '@context' => [
                '@vocab' => 'http://www.w3.org/ns/hydra/core#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'expects' => ['@id' => 'expects', '@type' => '@id'],
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Entrypoint/book',
                                '@type' => 'Link',
                                'label' => 'book',
                                'range' => [
                                    ['@id' => 'Collection'],
                                    ['owl:equivalentClass' => ['owl:allValuesFrom' => ['@id' => '#Book']]],
                                ],
                                'supportedOperation' => [
                                    [
                                        '@type' => ['Operation'],
                                        'method' => 'POST',
                                        'title' => 'postBook',
                                        'description' => 'Creates a Book resource.',
                                        'expects' => '#Book',
                                    ],
                                    [
                                        '@type' => ['Operation'],
                                        'method' => 'GET',
                                        'title' => 'getBookCollection',
                                        'description' => 'Retrieves the collection of Book resources.',
                                    ],
                                ],
                            ],
                            'title' => 'book',
                            'readable' => true,
                            'writeable' => false,
                        ],
                    ],
                ],
                [
                    '@id' => '#Book',
                    '@type' => 'Class',
                    'title' => 'Book',
                    'supportedOperation' => [
                        [
                            '@type' => ['Operation'],
                            'method' => 'GET',
                            'title' => 'getBook',
                            'description' => 'Retrieves a Book resource.',
                        ],
                        [
                            '@type' => ['Operation'],
                            'method' => 'PATCH',
                            'title' => 'patchBook',
                            'description' => 'Updates the Book resource.',
                            'expects' => '#Book',
                        ],
                        [
                            '@type' => ['Operation'],
                            'method' => 'DELETE',
                            'title' => 'deleteBook',
                            'description' => 'Deletes the Book resource.',
                        ],
                    ],
                    'supportedProperty' => [
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/book',
                                'range' => 'http://www.w3.org/2001/XMLSchema#string',
                                'label' => 'book',
                            ],
                            'title' => 'book',
                            'readable' => true,
                            'writeable' => true,
                            'required' => true,
                        ],
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/condition',
                                'range' => 'http://www.w3.org/2001/XMLSchema#string',
                                'label' => 'condition',
                            ],
                            'title' => 'condition',
                            'readable' => true,
                            'writeable' => true,
                        ],
                        [
                            '@type' => 'SupportedProperty',
                            'property' => [
                                '@id' => '#Book/author',
                                'range' => 'http://www.w3.org/2001/XMLSchema#string',
                                'label' => 'author',
                            ],
                            'title' => 'author',
                            'readable' => true,
                            'writeable' => false, // read-only
                        ],
                    ],
                ],
            ],
        ]));

        $expandedDocs = $this->expander->expand($docsJsonLd, 'https://localhost/');
        $affordances = $this->parser->extractClassOperations($this->parser->index($expandedDocs), 'https://localhost/#Book', ['book' => '/books']);

        $byName = [];
        foreach ($affordances as $a) {
            $byName[$a->name] = $a;
        }

        // --- POST: writable properties, required fields enforced ---
        $this->assertArrayHasKey('post_book', $byName);
        $post = $byName['post_book'];
        $this->assertSame('POST', $post->method);
        $this->assertSame('/books', $post->uri);
        $this->assertArrayHasKey('book', $post->inputSchema['properties']);
        $this->assertArrayHasKey('condition', $post->inputSchema['properties']);
        $this->assertArrayNotHasKey('author', $post->inputSchema['properties'], 'Read-only property excluded');
        $this->assertArrayNotHasKey('uri', $post->inputSchema['properties'], 'POST does not need uri');
        $this->assertContains('book', $post->inputSchema['required']);
        $this->assertNotContains('condition', $post->inputSchema['required'], 'Optional property not required');

        // --- GET item: only uri, no body properties ---
        $this->assertArrayHasKey('get_book', $byName);
        $get = $byName['get_book'];
        $this->assertSame('GET', $get->method);
        $this->assertNull($get->uri, 'A class operation targets the given uri');
        $this->assertArrayHasKey('uri', $get->inputSchema['properties']);
        $this->assertArrayNotHasKey('book', $get->inputSchema['properties'], 'GET must not include body properties');
        $this->assertArrayNotHasKey('condition', $get->inputSchema['properties'], 'GET must not include body properties');
        $this->assertContains('uri', $get->inputSchema['required']);
        $this->assertCount(1, $get->inputSchema['required'], 'GET only requires uri');

        // --- PATCH: writable properties present but none required (partial update) ---
        $this->assertArrayHasKey('patch_book', $byName);
        $patch = $byName['patch_book'];
        $this->assertSame('PATCH', $patch->method);
        $this->assertNull($patch->uri, 'A class operation targets the given uri');
        $this->assertArrayHasKey('uri', $patch->inputSchema['properties']);
        $this->assertArrayHasKey('book', $patch->inputSchema['properties']);
        $this->assertArrayHasKey('condition', $patch->inputSchema['properties']);
        $this->assertArrayNotHasKey('author', $patch->inputSchema['properties'], 'Read-only property excluded');
        // Only uri is required for PATCH — body properties are optional (partial update)
        $this->assertContains('uri', $patch->inputSchema['required']);
        $this->assertNotContains('book', $patch->inputSchema['required'], 'PATCH properties must not be required');
        $this->assertNotContains('condition', $patch->inputSchema['required'], 'PATCH properties must not be required');

        // --- DELETE: only uri, no body properties ---
        $this->assertArrayHasKey('delete_book', $byName);
        $delete = $byName['delete_book'];
        $this->assertSame('DELETE', $delete->method);
        $this->assertNull($delete->uri, 'A class operation targets the given uri');
        $this->assertArrayHasKey('uri', $delete->inputSchema['properties']);
        $this->assertArrayNotHasKey('book', $delete->inputSchema['properties'], 'DELETE must not include body properties');
        $this->assertArrayNotHasKey('condition', $delete->inputSchema['properties'], 'DELETE must not include body properties');
        $this->assertContains('uri', $delete->inputSchema['required']);
        $this->assertCount(1, $delete->inputSchema['required'], 'DELETE only requires uri');

        // --- GET collection: no properties at all ---
        $this->assertArrayHasKey('get_book_collection', $byName);
        $getColl = $byName['get_book_collection'];
        $this->assertSame('GET', $getColl->method);
        $this->assertSame('/books', $getColl->uri);
        $props = (array) $getColl->inputSchema['properties'];
        $this->assertEmpty($props, 'GET collection has no properties');
        $this->assertArrayNotHasKey('required', $getColl->inputSchema, 'GET collection has no required fields');
    }

    public function testSearchVariablesBecomeValidArgumentNames(): void
    {
        $variables = ['order[title]', 'condition', 'condition[]', 'collection', 'a b'];
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/books',
            '@type' => 'Collection',
            'search' => [
                '@type' => 'IriTemplate',
                'template' => '/books{?title}',
                'mapping' => array_map(static fn (string $variable): array => ['@type' => 'IriTemplateMapping', 'variable' => $variable, 'property' => 'x', 'required' => 'condition[]' === $variable], $variables),
            ],
        ]));

        [$search] = $this->parser->extractAffordances($this->expander->expand(clone $compactJsonLd, 'https://localhost/'), $compactJsonLd, ['book' => '/books']);

        $this->assertSame(
            ['order_title' => 'order[title]', 'condition' => 'condition', 'condition_list' => 'condition[]', 'collection' => 'collection', 'a_b' => 'a b'],
            $search->paramNames,
        );
        $this->assertSame(array_keys($search->paramNames), array_keys($search->inputSchema['properties']));
        $this->assertSame('Filter by condition[]', $search->inputSchema['properties']['condition_list']['description']);
        $this->assertSame(['condition_list'], $search->inputSchema['required']);
        $this->assertSame('Search books by: order_title, condition, condition_list, collection, a_b', $search->description);
        foreach (array_keys($search->inputSchema['properties']) as $name) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z0-9_.-]{1,64}$/', $name);
        }
    }

    public function testSearchOnCollectionOutsideTheEntrypointTakesTheCollection(): void
    {
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/books/1/reviews',
            '@type' => 'Collection',
            'search' => [
                '@type' => 'IriTemplate',
                'template' => '/books/1/reviews{?rating}',
                'mapping' => [['@type' => 'IriTemplateMapping', 'variable' => 'rating', 'property' => 'rating']],
            ],
        ]));

        [$search] = $this->parser->extractAffordances($this->expander->expand(clone $compactJsonLd, 'https://localhost/'), $compactJsonLd, ['book' => '/books']);

        $this->assertNull($search->uri);
        $this->assertSame(['rating' => 'rating'], $search->paramNames);
        $this->assertSame(['collection'], $search->inputSchema['required']);
        $this->assertArrayHasKey('rating', $search->inputSchema['properties']);
    }

    public function testSearchVariableNamedCollectionKeepsItsName(): void
    {
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/books/1/reviews',
            '@type' => 'Collection',
            'search' => [
                '@type' => 'IriTemplate',
                'template' => '/books/1/reviews{?collection}',
                'mapping' => [['@type' => 'IriTemplateMapping', 'variable' => 'collection', 'property' => 'collection', 'required' => true]],
            ],
        ]));

        [$search] = $this->parser->extractAffordances($this->expander->expand(clone $compactJsonLd, 'https://localhost/'), $compactJsonLd);

        $this->assertSame('collection_iri', $search->targetParam);
        $this->assertSame(['collection' => 'collection'], $search->paramNames);
        $this->assertSame(['collection_iri', 'collection'], $search->inputSchema['required']);
        $this->assertSame('Filter by collection', $search->inputSchema['properties']['collection']['description']);
    }

    public function testABodyPropertyNamedUriOrPayloadIsNotShadowedByATargetArgument(): void
    {
        $docs = $this->expander->expand(json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [[
                '@id' => 'https://localhost/#Webhook',
                '@type' => 'Class',
                'title' => 'Webhook',
                'supportedProperty' => [
                    ['@type' => 'SupportedProperty', 'property' => ['@id' => '#Webhook/uri', 'label' => 'uri'], 'title' => 'uri', 'required' => true, 'writeable' => true],
                    ['@type' => 'SupportedProperty', 'property' => ['@id' => '#Webhook/payload', 'label' => 'payload'], 'title' => 'payload', 'writeable' => true],
                ],
                'supportedOperation' => [['@type' => 'Operation', 'method' => 'PUT', 'title' => 'putWebhook']],
            ]],
        ])), 'https://localhost/');

        [$put] = $this->parser->extractClassOperations($this->parser->index($docs), 'https://localhost/#Webhook', []);

        $this->assertSame('resource_uri', $put->targetParam);
        $this->assertNull($put->payloadParam);
        $this->assertSame(['resource_uri', 'uri'], $put->inputSchema['required']);
        $this->assertSame(['resource_uri', 'uri', 'payload'], array_keys($put->inputSchema['properties']));
    }

    public function testInlineOperationTakesTheAdvertisingResource(): void
    {
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/orders/1',
            '@type' => 'Order',
            'operation' => [['@type' => 'Operation', 'method' => 'POST', 'title' => 'returnOrder']],
        ]));

        [$operation] = $this->parser->extractAffordances($this->expander->expand(clone $compactJsonLd, 'https://localhost/'), $compactJsonLd);

        $this->assertSame('return_order', $operation->name);
        $this->assertNull($operation->uri);
        $this->assertSame(['/orders/1'], $operation->advertisedBy);
        $this->assertSame(['uri'], $operation->inputSchema['required']);
        $this->assertArrayHasKey('payload', $operation->inputSchema['properties']);
    }

    public function testToolNamesAreValidMcpToolNames(): void
    {
        $compactJsonLd = json_decode(json_encode([
            '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#'],
            '@id' => '/orders/1',
            '@type' => 'Order',
            'operation' => [
                ['@type' => 'Operation', 'method' => 'POST', 'title' => 'Return the order (partially)!'],
                ['@type' => 'Operation', 'method' => 'PUT', 'title' => str_repeat('replaceTheWholeOrder', 5)],
            ],
        ]));

        [$return, $replace] = $this->parser->extractAffordances($this->expander->expand(clone $compactJsonLd, 'https://localhost/'), $compactJsonLd);

        $this->assertSame('return_the_order_partially', $return->name);
        $this->assertMatchesRegularExpression('/^[a-z0-9_]{1,64}$/', $replace->name);
        $this->assertStringStartsWith('replace_the_whole_order', $replace->name);
    }

    public function testLinkOperationsAreBoundToTheLinkFromEitherEnd(): void
    {
        $docs = $this->expander->expand($this->bookReviewsDocs(), 'https://localhost/');

        foreach (['https://schema.org/Book', 'https://schema.org/Review'] as $managedClass) {
            $byName = array_column($this->parser->extractClassOperations($this->parser->index($docs), $managedClass, ['book' => '/books']), null, 'name');

            $this->assertArrayHasKey('create_review', $byName, $managedClass);
            $create = $byName['create_review'];
            $this->assertSame('POST', $create->method);
            $this->assertNull($create->uri);
            $this->assertSame('reviews', $create->link);
            $this->assertSame('book', $create->parentParam);
            $this->assertSame(['book', 'body'], $create->inputSchema['required']);
            $this->assertArrayNotHasKey('uri', $create->inputSchema['properties']);
        }
    }

    public function testEntrypointLinkOperationTargetsTheEntrypointCollection(): void
    {
        $docs = $this->expander->expand($this->bookReviewsDocs(), 'https://localhost/');

        $byName = array_column($this->parser->extractClassOperations($this->parser->index($docs), 'https://schema.org/Review', ['book' => '/books']), null, 'name');
        $this->assertArrayNotHasKey('post_review', $byName, 'The entrypoint has no review link: the target is unknown');

        $byName = array_column($this->parser->extractClassOperations($this->parser->index($docs), 'https://schema.org/Review', ['book' => '/books', 'review' => '/reviews']), null, 'name');
        $this->assertSame('/reviews', $byName['post_review']->uri);
        $this->assertNull($byName['post_review']->link);
        $this->assertArrayNotHasKey('uri', $byName['post_review']->inputSchema['properties']);
        $this->assertSame('reviews', $byName['create_review']->link, 'Both links stay available');
    }

    public function testParentArgumentDoesNotShadowABodyProperty(): void
    {
        $docs = $this->bookReviewsDocs();
        $docs->supportedClass[1]->supportedProperty[] = json_decode(json_encode([
            '@type' => 'SupportedProperty',
            'property' => ['@id' => '#Review/book', 'label' => 'book', 'range' => 'http://www.w3.org/2001/XMLSchema#string'],
            'title' => 'book',
            'writeable' => true,
        ]));

        $byName = array_column($this->parser->extractClassOperations($this->parser->index($this->expander->expand($docs, 'https://localhost/')), 'https://schema.org/Book', []), null, 'name');

        $this->assertSame('book_iri', $byName['create_review']->parentParam);
        $this->assertSame(['book_iri', 'body'], $byName['create_review']->inputSchema['required']);
    }

    public function testEntrypointLinkOperationsResolveTheMemberClassFromMemberAssertion(): void
    {
        $docs = $this->expander->expand($this->memberAssertionDocs(), 'https://localhost/');

        $byName = array_column($this->parser->extractClassOperations($this->parser->index($docs), 'https://localhost/docs.jsonld#Book', ['book' => '/books']), null, 'name');

        $this->assertArrayHasKey('post_book', $byName);
        $this->assertSame('POST', $byName['post_book']->method);
        $this->assertSame('/books', $byName['post_book']->uri);
        $this->assertArrayHasKey('get_book_collection', $byName);
        $this->assertSame('GET', $byName['get_book_collection']->method);
        $this->assertSame('/books', $byName['get_book_collection']->uri);

        $byName = array_column($this->parser->extractClassOperations($this->parser->index($docs), 'https://localhost/docs.jsonld#Book', []), null, 'name');
        $this->assertArrayNotHasKey('post_book', $byName, 'The entrypoint has no book link: the target is unknown');
    }

    public function testEntrypointClassIsFoundByItsIdWhateverItsTitle(): void
    {
        $docs = $this->memberAssertionDocs();
        $docs->supportedClass[1]->title = 'The API entrypoint';

        $described = $this->parser->describeClassOperations($this->parser->index($this->expander->expand($docs, 'https://localhost/')), ['https://localhost/docs.jsonld#Book']);

        $this->assertSame(['GET', 'POST'], array_map(static fn (OperationDescription $operation): string => $operation->method, $described['collection']));
    }

    private function memberAssertionDocs(): \stdClass
    {
        return json_decode(json_encode([
            '@context' => [
                '@vocab' => 'http://www.w3.org/ns/hydra/core#',
                'hydra' => 'http://www.w3.org/ns/hydra/core#',
                'rdf' => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'expects' => ['@id' => 'expects', '@type' => '@id'],
                'returns' => ['@id' => 'returns', '@type' => '@id'],
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => '#Book',
                    '@type' => 'Class',
                    'title' => 'Book',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => ['@id' => '#Book/title', 'label' => 'title', 'range' => 'http://www.w3.org/2001/XMLSchema#string'],
                        'title' => 'title',
                        'required' => true,
                        'writeable' => true,
                    ]],
                ],
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => [
                            '@id' => '#Entrypoint/book',
                            '@type' => 'Link',
                            'domain' => '#Entrypoint',
                            'owl:maxCardinality' => 1,
                            'range' => 'hydra:Collection',
                            'memberAssertion' => [
                                'property' => ['@id' => 'rdf:type'],
                                'object' => ['@id' => '#Book'],
                            ],
                            'supportedOperation' => [
                                ['@type' => ['Operation', 'https://schema.org/FindAction'], 'description' => 'Retrieves the collection of Book resources.', 'method' => 'GET', 'title' => 'getBookCollection', 'returns' => 'hydra:Collection'],
                                ['@type' => ['Operation', 'https://schema.org/CreateAction'], 'expects' => '#Book', 'description' => 'Creates a Book resource.', 'method' => 'POST', 'title' => 'postBook', 'returns' => '#Book'],
                            ],
                        ],
                        'title' => 'getBookCollection',
                        'readable' => true,
                        'writeable' => false,
                    ]],
                ],
            ],
        ]));
    }

    private function bookReviewsDocs(): \stdClass
    {
        return json_decode(json_encode([
            '@context' => [
                '@vocab' => 'http://www.w3.org/ns/hydra/core#',
                'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#',
                'owl' => 'http://www.w3.org/2002/07/owl#',
                'label' => 'rdfs:label',
                'domain' => ['@id' => 'rdfs:domain', '@type' => '@id'],
                'range' => ['@id' => 'rdfs:range', '@type' => '@id'],
                'expects' => ['@id' => 'expects', '@type' => '@id'],
            ],
            '@id' => '/docs.jsonld',
            '@type' => 'ApiDocumentation',
            'supportedClass' => [
                [
                    '@id' => 'https://schema.org/Book',
                    '@type' => 'Class',
                    'title' => 'Book',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => [
                            '@id' => '#Book/reviews',
                            '@type' => 'Link',
                            'domain' => 'https://schema.org/Book',
                            'label' => 'reviews',
                            'range' => 'https://schema.org/Review',
                            'supportedOperation' => [
                                ['@type' => 'Operation', 'method' => 'POST', 'title' => 'createReview', 'expects' => 'https://schema.org/Review'],
                            ],
                        ],
                        'title' => 'reviews',
                        'writeable' => false,
                    ]],
                ],
                [
                    '@id' => 'https://schema.org/Review',
                    '@type' => 'Class',
                    'title' => 'Review',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => ['@id' => '#Review/body', 'label' => 'body', 'range' => 'http://www.w3.org/2001/XMLSchema#string'],
                        'title' => 'body',
                        'required' => true,
                        'writeable' => true,
                    ]],
                ],
                [
                    '@id' => '#Entrypoint',
                    '@type' => 'Class',
                    'title' => 'Entrypoint',
                    'supportedProperty' => [[
                        '@type' => 'SupportedProperty',
                        'property' => [
                            '@id' => '#Entrypoint/review',
                            '@type' => 'Link',
                            'range' => [
                                ['@id' => 'Collection'],
                                ['owl:equivalentClass' => ['owl:allValuesFrom' => ['@id' => 'https://schema.org/Review']]],
                            ],
                            'supportedOperation' => [
                                ['@type' => 'Operation', 'method' => 'POST', 'title' => 'postReview', 'expects' => 'https://schema.org/Review'],
                            ],
                        ],
                        'title' => 'review',
                    ]],
                ],
            ],
        ]));
    }
}
