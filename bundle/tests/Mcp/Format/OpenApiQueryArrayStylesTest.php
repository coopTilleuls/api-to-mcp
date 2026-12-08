<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Http\UpstreamCredentials;
use ApiToMcp\Mcp\Format\OpenApi\OpenApiDocuments;
use ApiToMcp\Mcp\Format\OpenApiFormat;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\QueryParameterStyle;
use ApiToMcp\Mcp\QueryString;
use ApiToMcp\Mcp\QueryStyle;
use ApiToMcp\Security\KeyedHash;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The fixture is written by hand, not captured: no third-party API at hand declares every style.
 */
class OpenApiQueryArrayStylesTest extends TestCase
{
    private const string FIXTURES = 'OpenApiQueryArrayStyles/';

    public function testEveryQueryParameterCarriesItsStyleAndExplode(): void
    {
        $get = $this->operations()['GET'];

        $this->assertEquals([
            'genre' => new QueryParameterStyle(QueryStyle::Form, true),
            'id' => new QueryParameterStyle(QueryStyle::Form, false),
            'tag' => new QueryParameterStyle(QueryStyle::SpaceDelimited, false),
            'mood' => new QueryParameterStyle(QueryStyle::PipeDelimited, false),
            'duration' => new QueryParameterStyle(QueryStyle::DeepObject),
            'limit' => new QueryParameterStyle(QueryStyle::Form, true),
        ], $get->queryStyles);
    }

    public function testPayloadOfAReadIsWrittenAsTheDocumentDeclares(): void
    {
        $get = $this->operations()['GET'];
        $payload = ['genre' => ['jazz', 'hard bop'], 'id' => [1, 2], 'tag' => ['live', 'trio'], 'mood' => ['calm', 'late'], 'duration' => ['min' => 60, 'max' => 300], 'limit' => 10];

        $this->assertSame(
            'genre=jazz&genre=hard%20bop&id=1,2&tag=live%20trio&mood=calm%7Clate&duration%5Bmin%5D=60&duration%5Bmax%5D=300&limit=10',
            QueryString::build($payload, $get->queryStyles),
        );
    }

    public function testQueryParameterOfAWriteCarriesItsStyle(): void
    {
        $delete = $this->operations()['DELETE'];

        $this->assertSame(['id'], $delete->queryParameters);
        $this->assertEquals(['id' => new QueryParameterStyle(QueryStyle::Form, false)], $delete->queryStyles);
    }

    /**
     * @return array<string, OperationDescription>
     */
    private function operations(): array
    {
        $client = new MockHttpClient(static fn (): MockResponse => CapturedResponse::mock(self::FIXTURES . 'document'), 'https://localhost');
        $format = new OpenApiFormat(new OpenApiDocuments($client, new ArrayAdapter(), new NullLogger(), new UpstreamCredentials([], new RequestStack(), new KeyedHash('secret')), 'https://localhost/openapi.json'));
        $response = new MockHttpClient(CapturedResponse::mock(self::FIXTURES . 'tracks'), 'https://localhost')->request('GET', '/tracks');
        $body = json_decode($response->getContent());
        $this->assertTrue($format->supports($response, $body));

        return array_column(array_map(static fn (OperationDescription $operation): array => [$operation->method, $operation], $format->describe('/tracks', $response, $body)->operations), 1, 0);
    }
}
