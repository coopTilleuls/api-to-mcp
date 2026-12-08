<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\JsonLd;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\JsonLd\Expander;
use ApiToMcp\JsonLd\HttpClientDocumentLoader;
use ApiToMcp\JsonLd\Vocab;
use ApiToMcp\Security\KeyedHash;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

final class HttpClientDocumentLoaderTest extends TestCase
{
    public function testTheContextLinkIsTheOneWithTheJsonLdContextRelation(): void
    {
        $loader = $this->loader(new MockHttpClient(new MockResponse('{}', ['response_headers' => ['link' => '<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation", </contexts/Book>; rel="http://www.w3.org/ns/json-ld#context"']]), 'https://localhost'));

        $this->assertSame('https://localhost/contexts/Book', $loader->loadDocument('https://localhost/books/1')->contextUrl);
    }

    public function testWellKnownContextsAreBundledAndNeverFetched(): void
    {
        $expander = new Expander($this->loader(new MockHttpClient(static fn (string $method, string $url): never => throw new \LogicException("No request expected, {$url} was requested."))));

        $hydra = $expander->expand(json_decode('{"@context":"http://www.w3.org/ns/hydra/context.jsonld","@id":"/books","@type":"Collection"}'), 'https://localhost/');
        $schema = $expander->expand(json_decode('{"@context":"https://schema.org/","@id":"/books/1","@type":"Book","name":"Hyperion"}'), 'https://localhost/');

        $this->assertSame([Vocab::COLLECTION], $hydra->first()?->types());
        $this->assertSame('Hyperion', $schema->first()?->value('http://schema.org/name'));
    }

    public function testASameOriginContextIsFetchedOnce(): void
    {
        $requests = 0;
        $expander = new Expander($this->loader(new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('{"@context":{"@vocab":"https://localhost/docs.jsonld#"}}');
        }, 'https://localhost')));

        $expander->expand(json_decode('{"@context":"/contexts/Book","@id":"/books/1","title":"Hyperion"}'), 'https://localhost/');
        $second = $expander->expand(json_decode('{"@context":"/contexts/Book","@id":"/books/2","title":"Dune"}'), 'https://localhost/');

        $this->assertSame(1, $requests);
        $this->assertSame('Dune', $second->first()?->value('https://localhost/docs.jsonld#title'));
    }

    private function loader(MockHttpClient $client): HttpClientDocumentLoader
    {
        return new HttpClientDocumentLoader($client, new ArrayAdapter(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')));
    }
}
