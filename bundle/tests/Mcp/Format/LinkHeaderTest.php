<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Mcp\Format\LinkHeader;
use ApiToMcp\Mcp\Format\WebLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class LinkHeaderTest extends TestCase
{
    public function testSeveralLinksInOneHeaderAndSeveralHeaders(): void
    {
        $links = LinkHeader::parse(self::response([
            '</books?page=1>; rel="first", </books?page=3>; rel="next"',
            '</books?page=9>; rel="last"',
        ]));

        $this->assertSame(
            [['/books?page=1', ['first']], ['/books?page=3', ['next']], ['/books?page=9', ['last']]],
            array_map(static fn (WebLink $link): array => [$link->target, $link->relations], $links),
        );
    }

    public function testParametersAreQuotedOrNotAndTheirNamesAreCaseInsensitive(): void
    {
        [$quoted, $token, $spaced] = LinkHeader::parse(self::response(['</a>; rel="next"; type="application/ld+json", </b>;rel=prev;type=application/json, </c> ;  REL = "up" ; Title = "The \"parent\" shelf"']));

        $this->assertSame([['next'], 'application/ld+json'], [$quoted->relations, $quoted->attribute('type')]);
        $this->assertSame([['prev'], 'application/json'], [$token->relations, $token->attribute('type')]);
        $this->assertSame([['up'], 'The "parent" shelf'], [$spaced->relations, $spaced->title()]);
    }

    public function testRelHoldsSeveralRelationTypesAndOnlyItsFirstOccurrenceCounts(): void
    {
        [$link, $extension, $none] = LinkHeader::parse(self::response(['</a>; rel="Start  https://example.net/rels/Shelf"; rel="next", </b>; rel=https://example.net/rels/shelf, </c>; title="no relation"']));

        $this->assertSame(['start', 'https://example.net/rels/shelf'], $link->relations);
        $this->assertSame(['https://example.net/rels/shelf'], $extension->relations);
        $this->assertSame([], $none->relations);
    }

    public function testCommasAndSemicolonsInsideQuotedStringsAndTargets(): void
    {
        $links = LinkHeader::parse(self::response(['</books?ids=1,2;sort=a>; rel="item"; title="Dune; Hyperion, Endymion", </next>; rel="next"']));

        $this->assertCount(2, $links);
        $this->assertSame('/books?ids=1,2;sort=a', $links[0]->target);
        $this->assertSame('Dune; Hyperion, Endymion', $links[0]->title());
        $this->assertSame('/next', $links[1]->target);
    }

    public function testEncodedTitleIsPreferred(): void
    {
        [$link] = LinkHeader::parse(self::response(['</a>; rel="next"; title="Naechste"; title*=UTF-8\'de\'N%c3%a4chste%20Seite']));

        $this->assertSame('Nächste Seite', $link->title());
    }

    public function testLinkAnchoredOnAnotherResourceIsNotALinkOfThisOne(): void
    {
        $links = LinkHeader::parse(self::response([
            '</books/2>; rel="next"; anchor="/books/1"',
            '</books/1/reviews>; rel="related"; anchor="https://localhost/shelves/3/books?page=2"',
            '</toc>; rel="section"; anchor="#chapter-2"',
        ]));

        $this->assertSame(['/books/1/reviews'], array_map(static fn (WebLink $link): string => $link->target, $links));
    }

    #[DataProvider('targets')]
    public function testTargetIsResolvedAgainstTheRequestUri(string $target, string $expected): void
    {
        [$link] = LinkHeader::parse(self::response(["<{$target}>; rel=\"next\""]));

        $this->assertSame($expected, $link->target);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function targets(): iterable
    {
        yield 'absolute path, as the bodies write it' => ['/books?page=3', '/books?page=3'];
        yield 'absolute URI' => ['https://other.example/books', 'https://other.example/books'];
        yield 'query only' => ['?page=3', 'https://localhost/shelves/3/books?page=3'];
        yield 'sibling' => ['authors', 'https://localhost/shelves/3/authors'];
        yield 'dot segments' => ['../../authors/./7?x=1', 'https://localhost/authors/7?x=1'];
        yield 'network path' => ['//other.example/books', 'https://other.example/books'];
        yield 'empty' => ['', 'https://localhost/shelves/3/books?page=2'];
        yield 'fragment only' => ['#top', 'https://localhost/shelves/3/books?page=2#top'];
    }

    public function testFindReturnsTheFirstTargetOfARelationType(): void
    {
        $response = self::response(['<https://localhost/docs.jsonld>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation", <openapi.json>; rel="describedby SERVICE-DESC"', '</other.json>; rel="service-desc"']);

        $this->assertSame('https://localhost/shelves/3/openapi.json', LinkHeader::find($response, 'service-desc'));
        $this->assertSame('https://localhost/docs.jsonld', LinkHeader::find($response, 'http://www.w3.org/ns/hydra/core#apiDocumentation'));
        $this->assertNull(LinkHeader::find($response, 'next'));
        $this->assertNull(LinkHeader::find(self::response([]), 'next'));
    }

    /**
     * @param list<string> $headers
     */
    private static function response(array $headers): ResponseInterface
    {
        return new MockHttpClient(new MockResponse('{}', ['response_headers' => ['link' => $headers]]), 'https://localhost')->request('GET', '/shelves/3/books?page=2');
    }
}
