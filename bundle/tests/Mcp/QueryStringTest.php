<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp;

use ApiToMcp\Mcp\QueryParameterStyle;
use ApiToMcp\Mcp\QueryString;
use ApiToMcp\Mcp\QueryStyle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QueryStringTest extends TestCase
{
    /**
     * @param array<string, mixed>               $parameters
     * @param array<string, QueryParameterStyle> $styles
     */
    #[DataProvider('styled')]
    public function testArraysAndObjectsAreWrittenInTheStyleOfTheirParameter(string $expected, array $parameters, array $styles): void
    {
        $this->assertSame($expected, QueryString::build($parameters, $styles));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, QueryParameterStyle>}>
     */
    public static function styled(): iterable
    {
        $list = ['color' => ['blue', 'black', 'brown']];
        $object = ['color' => ['R' => 100, 'G' => 200, 'B' => 150]];

        yield 'form, exploded by default' => ['color=blue&color=black&color=brown', $list, ['color' => new QueryParameterStyle()]];
        yield 'form, not exploded' => ['color=blue,black,brown', $list, ['color' => new QueryParameterStyle(explode: false)]];
        yield 'spaceDelimited, not exploded by default' => ['color=blue%20black%20brown', $list, ['color' => new QueryParameterStyle(QueryStyle::SpaceDelimited)]];
        yield 'pipeDelimited, not exploded by default' => ['color=blue%7Cblack%7Cbrown', $list, ['color' => new QueryParameterStyle(QueryStyle::PipeDelimited)]];
        yield 'spaceDelimited, exploded' => ['color=blue&color=black&color=brown', $list, ['color' => new QueryParameterStyle(QueryStyle::SpaceDelimited, true)]];
        yield 'pipeDelimited, exploded' => ['color=blue&color=black&color=brown', $list, ['color' => new QueryParameterStyle(QueryStyle::PipeDelimited, true)]];
        yield 'deepObject' => ['color%5BR%5D=100&color%5BG%5D=200&color%5BB%5D=150', $object, ['color' => new QueryParameterStyle(QueryStyle::DeepObject)]];
        yield 'form object, exploded' => ['R=100&G=200&B=150', $object, ['color' => new QueryParameterStyle()]];
        yield 'form object, not exploded' => ['color=R,100,G,200,B,150', $object, ['color' => new QueryParameterStyle(explode: false)]];
        yield 'a delimiter inside a value is encoded' => ['q=a%2Cb,c%20d', ['q' => ['a,b', 'c d']], ['q' => new QueryParameterStyle(explode: false)]];
        yield 'booleans are written as JSON writes them' => ['flag=true&flag=false', ['flag' => [true, false]], ['flag' => new QueryParameterStyle()]];
        yield 'an empty array is omitted' => ['page=2', ['color' => [], 'page' => 2], ['color' => new QueryParameterStyle()]];
        yield 'an empty array is omitted, not exploded' => ['', ['color' => []], ['color' => new QueryParameterStyle(explode: false)]];
        yield 'an empty array is omitted, pipe delimited' => ['', ['color' => []], ['color' => new QueryParameterStyle(QueryStyle::PipeDelimited)]];
        yield 'a scalar is not touched by a style' => ['limit=10&q=a%20b', ['limit' => 10, 'q' => 'a b'], ['limit' => new QueryParameterStyle(), 'q' => new QueryParameterStyle(explode: false)]];
        yield 'parameters keep their order' => ['a=1&b=2&b=3&c=4', ['a' => 1, 'b' => [2, 3], 'c' => 4], ['b' => new QueryParameterStyle()]];
    }

    public function testParameterWithoutStyleIsWrittenThePhpWay(): void
    {
        $this->assertSame('tags%5B0%5D=a&tags%5B1%5D=b&page=2', QueryString::build(['tags' => ['a', 'b'], 'page' => 2]));
        $this->assertSame('', QueryString::build([]));
        $this->assertSame('page=2', QueryString::build(['skipped' => null, 'page' => 2]));
    }

    public function testBooleansAreWrittenAsJsonWritesThem(): void
    {
        $this->assertSame('archived=true&draft=false&page=1&zero=0', QueryString::build(['archived' => true, 'draft' => false, 'page' => 1, 'zero' => 0]));
        $this->assertSame('exists%5Bisbn%5D=true&exists%5Breviews%5D%5Bbody%5D=false', QueryString::build(['exists' => ['isbn' => true, 'reviews' => ['body' => false]]]));
        $this->assertSame('flags%5B0%5D=true&flags%5B1%5D=false', QueryString::build(['flags' => [true, false]]));
        $this->assertSame('f%5B0%5D%5B0%5D=true', QueryString::build(['f' => [[true]]], ['f' => new QueryParameterStyle()]));
        $this->assertSame('filter%5Bactive%5D=true', QueryString::build(['filter' => ['active' => true]], ['filter' => new QueryParameterStyle(QueryStyle::DeepObject)]));
    }

    public function testNestedArrayIsLeftToThePhpWay(): void
    {
        $this->assertSame('f%5B0%5D%5B0%5D=a', QueryString::build(['f' => [['a']]], ['f' => new QueryParameterStyle()]));
    }

    public function testQueryIsAppendedToAUri(): void
    {
        $this->assertSame('/tracks', QueryString::append('/tracks', ''));
        $this->assertSame('/tracks?genre=jazz', QueryString::append('/tracks', 'genre=jazz'));
        $this->assertSame('/tracks?page=2&genre=jazz', QueryString::append('/tracks?page=2', 'genre=jazz'));
    }

    public function testQueryIsInsertedBeforeTheFragment(): void
    {
        $this->assertSame('/tracks?genre=jazz#top', QueryString::append('/tracks#top', 'genre=jazz'));
        $this->assertSame('/tracks?page=2&genre=jazz#top', QueryString::append('/tracks?page=2#top', 'genre=jazz'));
        $this->assertSame('/tracks?genre=jazz#a?b', QueryString::append('/tracks#a?b', 'genre=jazz'));
    }
}
