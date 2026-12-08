<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class HalFormsFormatTest extends TestCase
{
    private const array BOOK = [
        'title' => 'Hyperion',
        'status' => 'draft',
        '_links' => [
            'self' => ['href' => '/books/1'],
            'curies' => [['name' => 'ex', 'href' => '/rels/{rel}', 'templated' => true]],
            'author' => ['href' => '/authors/7', 'title' => 'Dan Simmons'],
            'search' => ['href' => '/books{?q}', 'templated' => true],
            'reviews' => [['href' => '/books/1/reviews'], ['href' => '/books/1/reviews?page=2', 'title' => 'Older reviews']],
        ],
        '_embedded' => ['author' => ['name' => 'Dan Simmons']],
        '_templates' => [
            'default' => [
                'title' => 'Update book',
                'method' => 'put',
                'properties' => [
                    ['name' => 'id', 'readOnly' => true],
                    ['name' => 'title', 'required' => true, 'maxLength' => 200, 'minLength' => 1, 'prompt' => 'Title of the book'],
                    ['name' => 'isbn', 'regex' => '^[0-9-]+$'],
                    ['name' => 'rating', 'type' => 'range', 'min' => 1, 'max' => 5],
                    ['name' => 'condition', 'options' => ['inline' => [['prompt' => 'New', 'value' => 'new'], ['prompt' => 'Used', 'value' => 'used']]]],
                    ['name' => 'format', 'options' => ['inline' => ['paperback', 'hardcover']]],
                    ['name' => 'available', 'type' => 'checkbox'],
                    ['name' => 'releasedOn', 'type' => 'date'],
                    ['name' => 'contact', 'type' => 'email'],
                ],
            ],
            'publish' => ['method' => 'POST', 'target' => '/books/1/publication', 'properties' => []],
        ],
    ];

    public function testSupportsHalMediaTypesOnly(): void
    {
        $format = new HalFormsFormat();
        $body = json_decode(json_encode(self::BOOK));

        $this->assertTrue($format->supports(self::response('application/prs.hal-forms+json'), $body));
        $this->assertTrue($format->supports(self::response('application/hal+json; charset=utf-8'), $body));
        $this->assertFalse($format->supports(self::response('application/json'), $body));
        $this->assertFalse($format->supports(self::response('application/ld+json'), $body));
        $this->assertFalse($format->supports(self::response('application/hal+json'), null));
    }

    public function testResourceKeepsEmbeddedAndDropsTemplates(): void
    {
        $described = $this->describe(self::BOOK, '/books/1?expand=author');

        $this->assertSame('/books/1', $described->uri);
        $this->assertObjectNotHasProperty('_templates', $described->resource);
        $this->assertSame('Dan Simmons', $described->resource->_embedded->author->name);
        $this->assertSame(['GET'], array_map(static fn ($operation): string => $operation->method, $described->operations));
    }

    public function testDefaultTemplateIsNamedAfterItsTitleAndTargetsSelf(): void
    {
        $actions = $this->actionsByName($this->describe(self::BOOK));

        $this->assertSame(['update_book', 'publish'], array_keys($actions));
        $this->assertSame('/books/1', $actions['update_book']->target);
        $this->assertSame('PUT', $actions['update_book']->method);
        $this->assertSame('Update book', $actions['update_book']->description);
        $this->assertSame('application/json', $actions['update_book']->encodingType);
        $this->assertSame('/books/1/publication', $actions['publish']->target);
        $this->assertSame('POST', $actions['publish']->method);
        $this->assertSame('publish', $actions['publish']->description);
    }

    public function testRelativeReferencesAreResolvedAgainstTheUrlThatWasRead(): void
    {
        $body = [
            '_links' => ['self' => ['href' => '1'], 'author' => ['href' => '../authors/7'], 'reviews' => ['href' => '/books/1/reviews']],
            '_templates' => ['publish' => ['method' => 'POST', 'target' => '1/publication']],
        ];
        $response = new MockHttpClient(new MockResponse('{}', ['response_headers' => ['content-type' => 'application/prs.hal-forms+json']]), 'https://localhost')->request('GET', '/api/books/1');

        $described = new HalFormsFormat()->describe('/api/books/1', $response, json_decode(json_encode($body)));

        $this->assertSame('https://localhost/api/books/1', $described->uri);
        $this->assertSame('https://localhost/api/books/1/publication', $described->actions[0]->target);
        $this->assertSame(['https://localhost/api/authors/7', '/books/1/reviews'], array_map(static fn (ResourceLink $link): string => $link->uri, $described->links));
    }

    public function testUntitledDefaultTemplateIsNamedAfterItsMethod(): void
    {
        $body = ['_links' => ['self' => ['href' => '/books/1']], '_templates' => ['default' => ['method' => 'DELETE', 'contentType' => 'application/x-www-form-urlencoded']]];

        [$action] = $this->describe($body)->actions;

        $this->assertSame('delete', $action->name);
        $this->assertSame('DELETE', $action->method);
        $this->assertSame('application/x-www-form-urlencoded', $action->encodingType);
    }

    public function testTemplateWithoutMethodIsAGet(): void
    {
        [$action] = $this->describe(['_templates' => ['default' => ['title' => 'Search books', 'target' => '/books']]], '/books/1')->actions;

        $this->assertSame('search_books', $action->name);
        $this->assertSame('GET', $action->method);
        $this->assertSame('/books', $action->target);
    }

    public function testPropertiesMapToAClosedSchema(): void
    {
        $schema = json_decode(json_encode($this->actionsByName($this->describe(self::BOOK))['update_book']->inputSchema), true);

        $this->assertSame([
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'description' => 'Title of the book', 'minLength' => 1, 'maxLength' => 200],
                'isbn' => ['type' => 'string', 'pattern' => '^[0-9-]+$'],
                'rating' => ['type' => 'number', 'minimum' => 1, 'maximum' => 5],
                'condition' => ['type' => 'string', 'enum' => ['new', 'used']],
                'format' => ['type' => 'string', 'enum' => ['paperback', 'hardcover']],
                'available' => ['type' => 'boolean'],
                'releasedOn' => ['type' => 'string', 'format' => 'date'],
                'contact' => ['type' => 'string', 'format' => 'email'],
            ],
            'required' => ['title'],
            'additionalProperties' => false,
        ], $schema);
    }

    public function testClosedSchemaRejectsUnknownFieldsAndJsonLdKeywords(): void
    {
        $schema = $this->actionsByName($this->describe(self::BOOK))['update_book']->inputSchema;
        $validator = new SchemaValidator();

        $this->assertSame([], $validator->validateAgainstJsonSchema(['title' => 'Endymion'], $schema));
        $this->assertNotSame([], $validator->validateAgainstJsonSchema(['title' => 'Endymion', 'pages' => 3], $schema));
        $this->assertNotSame([], $validator->validateAgainstJsonSchema(['title' => 'Endymion', '@id' => '/books/2'], $schema));
    }

    public function testTemplateWithoutPropertiesStaysOpen(): void
    {
        $schema = $this->actionsByName($this->describe(self::BOOK))['publish']->inputSchema;

        $this->assertSame('{"type":"object","properties":{}}', json_encode($schema));
    }

    public function testLinksSkipSelfAndCuriesAndExposeTemplatesOnOtherPaths(): void
    {
        $links = array_map(static fn (ResourceLink $link): array => $link->toArray(), $this->describe(self::BOOK)->links);

        $this->assertSame([
            ['rel' => 'author', 'uri' => '/authors/7', 'title' => 'Dan Simmons'],
            ['rel' => 'search', 'uri' => '/books', 'title' => 'Accepts query parameters: q'],
            ['rel' => 'reviews', 'uri' => '/books/1/reviews'],
            ['rel' => 'reviews', 'uri' => '/books/1/reviews?page=2', 'title' => 'Older reviews'],
        ], $links);
    }

    public function testTemplatedLinksLeaveTheResourceBody(): void
    {
        $described = $this->describe(['_links' => [
            'self' => ['href' => '/books'],
            'search' => ['href' => '/books{?author}', 'templated' => true],
            'next' => ['href' => '/books?page=2'],
            'find' => [['href' => '/books{?isbn}', 'templated' => true], ['href' => '/books/latest']],
        ]], '/books');

        $this->assertSame(
            ['self' => ['href' => '/books'], 'next' => ['href' => '/books?page=2'], 'find' => [['href' => '/books/latest']]],
            json_decode(json_encode($described->resource->_links), true),
        );
    }

    public function testSearchTemplateOnSelfPathBecomesGetQueryParameters(): void
    {
        $body = ['_links' => [
            'self' => ['href' => '/books?page=2'],
            'search' => ['href' => '/books{?author,title,status,page}', 'templated' => true],
            'again' => ['href' => '/books{?author,isbn}', 'templated' => true],
        ]];

        $described = $this->describe($body, '/books?page=2');

        $this->assertSame([], $described->links);
        $this->assertSame(
            '{"type":"object","properties":{"author":{"type":"string"},"title":{"type":"string"},"status":{"type":"string"},"page":{"type":"string"},"isbn":{"type":"string"}}}',
            json_encode($described->operation('GET')->inputSchema),
        );
    }

    public function testTemplatedSelfLinkIsReadAsTheResourcePath(): void
    {
        $body = ['_links' => ['self' => ['href' => '/books{?author}', 'templated' => true]]];

        $described = $this->describe($body, '/books?author=Dickson');

        $this->assertSame('{"type":"object","properties":{"author":{"type":"string"}}}', json_encode($described->operation('GET')->inputSchema));
    }

    public function testQueryContinuationAfterALiteralQuery(): void
    {
        $body = ['_links' => ['self' => ['href' => '/books'], 'search' => ['href' => '/books?sort=title{&page,status}', 'templated' => true]]];

        $described = $this->describe($body, '/books');

        $this->assertSame(['page', 'status'], array_keys(json_decode(json_encode($described->operation('GET')->inputSchema), true)['properties']));
        $this->assertSame([], $described->links);
    }

    public function testTemplateOnAnotherPathIsALinkWithItsTitle(): void
    {
        $body = ['_links' => ['self' => ['href' => '/'], 'search' => ['href' => '/books{?author,title}', 'templated' => true, 'title' => 'Filter books']]];

        $described = $this->describe($body, '/');

        $this->assertSame([['rel' => 'search', 'uri' => '/books', 'title' => 'Filter books']], array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links));
        $this->assertSame('{"type":"object","properties":{}}', json_encode($described->operation('GET')->inputSchema));
    }

    public function testExplodeModifierIsStripped(): void
    {
        $body = ['_links' => ['self' => ['href' => '/books'], 'search' => ['href' => '/books{?author*,status}', 'templated' => true]]];

        $this->assertSame(['author', 'status'], array_keys(json_decode(json_encode($this->describe($body, '/books')->operation('GET')->inputSchema), true)['properties']));
    }

    #[DataProvider('unsupportedTemplates')]
    public function testUnsupportedTemplateStaysSkipped(string $href): void
    {
        $body = ['_links' => ['self' => ['href' => '/books/1'], 'other' => ['href' => $href, 'templated' => true]]];

        $described = $this->describe($body, '/books/1');

        $this->assertSame([], $described->links);
        $this->assertSame('{"type":"object","properties":{}}', json_encode($described->operation('GET')->inputSchema));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedTemplates(): iterable
    {
        yield 'path expression' => ['/books/{id}'];
        yield 'path segment expression' => ['/books{/id}'];
        yield 'fragment expression' => ['/books{#id}'];
        yield 'several expressions' => ['/books{?a}{&b}'];
        yield 'expression before literal' => ['{?a}/books'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function describe(array $body, string $uri = '/books/1'): DescribedResource
    {
        return new HalFormsFormat()->describe($uri, self::response('application/prs.hal-forms+json'), json_decode(json_encode($body)));
    }

    /**
     * @return array<string, ResourceAction>
     */
    private function actionsByName(DescribedResource $described): array
    {
        return array_column(array_map(static fn (ResourceAction $action): array => [$action->name, $action], $described->actions), 1, 0);
    }

    private static function response(string $contentType): ResponseInterface
    {
        return new MockHttpClient(new MockResponse('{}', ['response_headers' => ['content-type' => $contentType]]), 'https://localhost')->request('GET', '/books/1');
    }
}
