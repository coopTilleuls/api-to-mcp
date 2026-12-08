<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use ApiToMcp\Mcp\PotentialActionReader;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\RequestStack;

class PotentialActionReaderTest extends TestCase
{
    private const array ACTION_CONTEXT = [
        '@id' => 'https://schema.org/potentialAction',
        '@context' => ['@vocab' => 'https://schema.org/', 'schema' => 'https://schema.org/'],
    ];

    private Expander $expander;
    private PotentialActionReader $reader;

    protected function setUp(): void
    {
        $this->expander = new Expander(new HttpClientDocumentLoader(new MockHttpClient(), new ArrayAdapter(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret'))), 'https://localhost/');
        $this->reader = new PotentialActionReader();
    }

    public function testActionWithoutInput(): void
    {
        [$publish] = $this->read([
            ['@type' => 'PublishAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/publication', 'httpMethod' => 'POST', 'contentType' => 'application/ld+json']],
        ]);

        $this->assertSame('publish', $publish->name);
        $this->assertSame('/books/42/publication', $publish->target);
        $this->assertSame('POST', $publish->method);
        $this->assertNull($publish->encodingType);
        $this->assertSame(['type' => 'object', 'properties' => []], json_decode(json_encode($publish->inputSchema), true));
    }

    public function testRequiredInputHints(): void
    {
        [$archive] = $this->read([
            [
                '@type' => 'ArchiveAction',
                'description' => 'Move the book to the archive.',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/archive', 'httpMethod' => 'post', 'encodingType' => ['application/ld+json', 'application/json']],
                'reason-input' => 'required',
            ],
        ]);

        $this->assertSame('archive', $archive->name);
        $this->assertSame('POST', $archive->method);
        $this->assertSame('Move the book to the archive.', $archive->description);
        $this->assertSame('application/ld+json', $archive->encodingType);
        $this->assertSame(['reason'], $archive->inputSchema['required']);
        $this->assertArrayHasKey('reason', $archive->inputSchema['properties']);
    }

    public function testActionWithInputPropertiesIsClosedToUnknownFields(): void
    {
        [$archive] = $this->read([
            ['@type' => 'ArchiveAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/archive', 'httpMethod' => 'POST'], 'reason-input' => 'required'],
        ]);

        $schema = json_decode(json_encode($archive->inputSchema), true);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['^@(id|type|context)$' => []], $schema['patternProperties']);
        $this->assertStringContainsString('"patternProperties":{"^@(id|type|context)$":{}}', json_encode($archive->inputSchema));
    }

    public function testActionWithoutInputPropertiesStaysOpen(): void
    {
        [$publish] = $this->read([
            ['@type' => 'PublishAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/publication', 'httpMethod' => 'POST']],
        ]);

        $this->assertArrayNotHasKey('additionalProperties', $publish->inputSchema);
    }

    public function testActionOnAnotherMethodStaysOpen(): void
    {
        [$lookup] = $this->read([
            ['@type' => 'SearchAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/lookup', 'httpMethod' => 'GET'], 'query-input' => 'required'],
        ]);

        $this->assertArrayNotHasKey('additionalProperties', $lookup->inputSchema);
    }

    public function testInputHintsNestedUnderResult(): void
    {
        [$create] = $this->read([
            [
                '@type' => 'CreateAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books', 'httpMethod' => 'POST', 'encodingType' => 'application/ld+json'],
                'result' => ['@type' => 'Book', 'title-input' => 'required'],
            ],
        ]);

        $this->assertSame('create', $create->name);
        $this->assertSame(['title'], $create->inputSchema['required']);
    }

    public function testInputNamedByItsHintIsTheTemplateVariable(): void
    {
        [$search] = $this->read([
            [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books{?search_term}', 'httpMethod' => 'GET'],
                'query-input' => 'required maxlength=100 name=search_term',
            ],
        ]);

        $this->assertSame(['search_term'], array_keys($search->inputSchema['properties']));
        $this->assertSame(['search_term'], $search->inputSchema['required']);
    }

    public function testInputSpecifiedAsAPropertyValueSpecification(): void
    {
        [$review] = $this->read([
            [
                '@type' => 'ReviewAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/reviews', 'httpMethod' => 'POST'],
                'result' => ['@type' => 'Review', 'reviewBody-input' => ['@type' => 'PropertyValueSpecification', 'valueName' => 'body', 'valueRequired' => true]],
            ],
        ]);

        $this->assertSame(['body'], array_keys($review->inputSchema['properties']));
        $this->assertSame(['body'], $review->inputSchema['required']);
    }

    public function testRelativeUrlTemplateIsResolvedAgainstTheUrlThatWasRead(): void
    {
        [$publish] = $this->read([
            ['@type' => 'PublishAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '42/publication{?notify}', 'httpMethod' => 'POST']],
        ], 'https://localhost/api/books/42');

        $this->assertSame('https://localhost/api/books/42/publication{?notify}', $publish->target);
    }

    public function testSameTypeTwiceKeepsDistinctNames(): void
    {
        $actions = $this->read([
            ['@type' => 'CreateAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/reviews', 'httpMethod' => 'POST']],
            ['@type' => 'CreateAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/notes', 'httpMethod' => 'POST']],
        ]);

        $this->assertSame(['create', 'create_2'], array_column($actions, 'name'));
    }

    public function testActionWithoutTargetIsUnavailableWithItsReason(): void
    {
        [$publish] = $this->read([['@type' => 'PublishAction', 'description' => 'This book cannot be published.']]);

        $this->assertSame('publish', $publish->name);
        $this->assertFalse($publish->available);
        $this->assertSame('This book cannot be published.', $publish->reason);
        $this->assertNull($publish->target);
        $this->assertNull($publish->method);
        $this->assertSame(['action' => 'publish', 'available' => false, 'reason' => 'This book cannot be published.'], $publish->toArray());
    }

    public function testActionWithoutTargetNorDescriptionHasNoReason(): void
    {
        [$publish] = $this->read([['@type' => 'PublishAction']]);

        $this->assertFalse($publish->available);
        $this->assertNull($publish->reason);
        $this->assertSame(['action' => 'publish', 'available' => false], $publish->toArray());
    }

    public function testAvailableAndUnavailableActionsAreReadSideBySide(): void
    {
        $actions = $this->read([
            ['@type' => 'PublishAction', 'description' => 'This book cannot be published.'],
            ['@type' => 'ArchiveAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/archive', 'httpMethod' => 'POST']],
        ]);

        $this->assertSame(['publish', 'archive'], array_column($actions, 'name'));
        $this->assertSame([false, true], array_column($actions, 'available'));
        $this->assertSame('/books/42/archive', $actions[1]->target);
    }

    public function testSameTypeAvailableThenUnavailableKeepsDistinctNames(): void
    {
        $actions = $this->read([
            ['@type' => 'CreateAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => '/books/42/reviews', 'httpMethod' => 'POST']],
            ['@type' => 'CreateAction'],
        ]);

        $this->assertSame(['create', 'create_2'], array_column($actions, 'name'));
    }

    public function testNoPotentialActionYieldsNothing(): void
    {
        $this->assertSame([], $this->read(null));
    }

    /**
     * @param list<array<string, mixed>>|null $potentialAction
     *
     * @return list<ResourceAction>
     */
    private function read(?array $potentialAction, string $url = 'https://localhost/books/42'): array
    {
        $resource = [
            '@context' => ['@vocab' => 'https://localhost/docs.jsonld#', 'potentialAction' => self::ACTION_CONTEXT],
            '@id' => '/books/42',
            '@type' => 'Book',
            'title' => 'Hyperion',
        ];
        if (null !== $potentialAction) {
            $resource['potentialAction'] = $potentialAction;
        }

        return $this->reader->read($this->expander->expand(json_decode(json_encode($resource))), $url);
    }
}
