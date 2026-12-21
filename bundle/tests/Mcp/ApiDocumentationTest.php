<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Http\SameOriginHttpClient;
use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use ApiToMcp\Mcp\ApiDocumentation;
use ApiToMcp\Mcp\HydraResponseParser;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ApiDocumentationTest extends TestCase
{
    private const string REL = 'http://www.w3.org/ns/hydra/core#apiDocumentation';

    public function testDocumentationIsFoundByItsRelationType(): void
    {
        $this->assertSame('https://localhost/docs.jsonld', ApiDocumentation::linkedFrom(self::response(['<https://localhost/docs.jsonld>; rel="' . self::REL . '"', '<https://localhost:443/.well-known/mercure>; rel="mercure"'])));
        $this->assertSame('/docs.jsonld', ApiDocumentation::linkedFrom(self::response(['</docs.jsonld>; rel="' . self::REL . '", </.well-known/mercure>; rel="mercure"'])));
        $this->assertNull(ApiDocumentation::linkedFrom(self::response(['</.well-known/mercure>; rel="mercure"'])));
        $this->assertNull(ApiDocumentation::linkedFrom(self::response([])));
    }

    public function testDocumentationIsNotTheFirstLinkOfTheHeaderThatNamesIt(): void
    {
        $header = '<http://www.w3.org/ns/hydra/error>; rel="http://www.w3.org/ns/json-ld#error",<https://localhost/docs.jsonld>; rel="' . self::REL . '"';

        $this->assertSame('https://localhost/docs.jsonld', ApiDocumentation::linkedFrom(self::response([$header])));
    }

    public function testTheDocumentationIsFetchedOnceAndIndexedOncePerRequest(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse(json_encode([
                '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#', 'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#', 'range' => ['@id' => 'rdfs:range', '@type' => '@id']],
                '@id' => '/docs.jsonld',
                '@type' => 'ApiDocumentation',
                'entrypoint' => ['@id' => '/'],
                'supportedClass' => [
                    ['@id' => '#Book', '@type' => 'Class', 'title' => 'Book'],
                    ['@id' => '#Entrypoint', '@type' => 'Class', 'title' => 'Entrypoint', 'supportedProperty' => [[
                        'property' => ['@id' => '#Entrypoint/book', '@type' => 'Link', 'range' => '#Book'],
                        'title' => 'book',
                    ]]],
                ],
            ], \JSON_THROW_ON_ERROR));
        }, 'https://localhost');
        $credentials = new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret'));
        $documentation = new ApiDocumentation($client, new Expander(new HttpClientDocumentLoader($client, new ArrayAdapter(), $credentials)), new HydraResponseParser(), new ArrayAdapter(), new NullLogger(), $credentials);

        $first = $documentation->forUrl('https://localhost/docs.jsonld');

        $this->assertNotNull($first);
        $this->assertSame($first, $documentation->forUrl('https://localhost/docs.jsonld'));
        $this->assertSame(['book' => 'https://localhost/docs.jsonld#Book'], $first->entrypointLinkClasses);
        $this->assertSame('https://localhost/', $first->entrypoint);

        $documentation->reset();
        $next = $documentation->forUrl('https://localhost/docs.jsonld');

        $this->assertNotSame($first, $next, 'A request does not see the objects of the previous one');
        $this->assertSame($first->entrypointLinkClasses, $next?->entrypointLinkClasses);
        $this->assertSame(1, $requests);
    }

    public function testRelativeIdsOfTheDocumentationAreResolvedAgainstItsFinalUrl(): void
    {
        $client = new SameOriginHttpClient(new MockHttpClient(static fn (string $method, string $url): MockResponse => match ($url) {
            'https://localhost/docs.jsonld' => new MockResponse('', ['http_code' => 301, 'response_headers' => ['Location' => '/api/docs.jsonld']]),
            default => new MockResponse(json_encode([
                '@context' => ['@vocab' => 'http://www.w3.org/ns/hydra/core#', 'rdfs' => 'http://www.w3.org/2000/01/rdf-schema#', 'range' => ['@id' => 'rdfs:range', '@type' => '@id']],
                '@id' => 'docs.jsonld',
                '@type' => 'ApiDocumentation',
                'entrypoint' => ['@id' => './'],
                'supportedClass' => [
                    ['@id' => '#Book', '@type' => 'Class', 'title' => 'Book'],
                    ['@id' => '#Entrypoint', '@type' => 'Class', 'title' => 'Entrypoint', 'supportedProperty' => [[
                        'property' => ['@id' => '#Entrypoint/book', '@type' => 'Link', 'range' => '#Book'],
                        'title' => 'book',
                    ]]],
                ],
            ], \JSON_THROW_ON_ERROR)),
        }, 'https://localhost'), 'https://localhost');
        $credentials = new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret'));
        $documentation = new ApiDocumentation($client, new Expander(new HttpClientDocumentLoader($client, new ArrayAdapter(), $credentials)), new HydraResponseParser(), new ArrayAdapter(), new NullLogger(), $credentials);

        $docs = $documentation->forUrl('https://localhost/docs.jsonld');

        $this->assertSame(['book' => 'https://localhost/api/docs.jsonld#Book'], $docs?->entrypointLinkClasses);
        $this->assertSame('https://localhost/api/', $docs->entrypoint);
    }

    /**
     * @param list<string> $headers
     */
    private static function response(array $headers): ResponseInterface
    {
        return new MockHttpClient(new MockResponse('{}', ['response_headers' => ['link' => $headers]]), 'https://localhost')->request('GET', '/books');
    }
}
