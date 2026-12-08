<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\QueryString;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\TestCase;

/**
 * A HAL-FORMS collection captured from API Platform: its filters come as a templated `search` link whose
 * variables keep the PHP bracket notation (order[title], condition[]), as hydra:search does.
 */
class HalCollectionSearchLinkTest extends TestCase
{
    public function testSearchLinkOfTheCollectionBecomesTheQueryParametersOfItsGet(): void
    {
        $response = CapturedResponse::mock('HalCollectionSearchLink/books');
        $body = json_decode(CapturedResponse::body('HalCollectionSearchLink/books'));

        $this->assertSame('/books{?order[title],title,author,condition,condition[]}', $body->_links->search->href);

        $format = new HalFormsFormat();
        $this->assertTrue($format->supports($response, $body));
        $described = $format->describe('/books', $response, $body);

        $this->assertSame('/books?page=1', $described->uri);
        $this->assertSame(
            ['order[title]', 'title', 'author', 'condition', 'condition[]'],
            array_keys(json_decode(json_encode($described->operation('GET')?->inputSchema), true)['properties']),
        );
        $this->assertNotContains('search', array_map(static fn (ResourceLink $link): string => $link->rel, $described->links));
        $this->assertObjectNotHasProperty('search', $described->resource->_links);
    }

    public function testBracketedVariableIsSentAsThePhpQueryParameterItNames(): void
    {
        $this->assertSame(
            '/books?author=Dan%20Simmons&order%5Btitle%5D=asc&condition%5B%5D=https%3A%2F%2Fschema.org%2FUsedCondition',
            QueryString::append('/books', QueryString::build(['author' => 'Dan Simmons', 'order[title]' => 'asc', 'condition[]' => 'https://schema.org/UsedCondition'])),
        );
    }
}
