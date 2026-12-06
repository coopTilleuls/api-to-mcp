<?php

declare(strict_types=1);

namespace App\Tests\Mcp\Format;

use App\Http\NegotiatingHttpClient;
use App\Mcp\DescribedResource;
use App\Mcp\Format\HalFormsFormat;
use App\Mcp\Format\HydraFormat;
use App\Mcp\Format\JsonApiFormat;
use App\Mcp\Format\OpenApiFormat;
use App\Mcp\Format\ResourceFormat;
use App\Mcp\Format\UpstreamAccept;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class UpstreamAcceptTest extends TestCase
{
    private const array FORMATS = [HydraFormat::class, HalFormsFormat::class, JsonApiFormat::class, OpenApiFormat::class];
    private const string NEGOTIATED = 'application/ld+json, application/prs.hal-forms+json;q=0.9, application/hal+json;q=0.8, application/vnd.api+json;q=0.7, application/json;q=0.6';

    public function testEveryFormatDeclaresItsMediaTypesAndWhetherTheySayWhatAResourceAllows(): void
    {
        $this->assertSame(['application/ld+json' => true], HydraFormat::mediaTypes());
        $this->assertSame(['application/prs.hal-forms+json' => true, 'application/hal+json' => false], HalFormsFormat::mediaTypes());
        $this->assertSame(['application/vnd.api+json' => false], JsonApiFormat::mediaTypes());
        $this->assertSame(['application/json' => false], OpenApiFormat::mediaTypes());
    }

    public function testAcceptListsTheMediaTypesOfTheFormatsInTheirOrder(): void
    {
        $this->assertSame(self::NEGOTIATED, new UpstreamAccept(self::FORMATS)->value());
    }

    public function testMediaTypesThatSayWhatAResourceAllowsComeFirst(): void
    {
        $blind = new class implements ResourceFormat {
            public static function mediaTypes(): array
            {
                return ['application/vnd.blind+json' => false, 'application/vnd.acting+json' => true];
            }

            public function supports(ResponseInterface $response, \stdClass|array|null $body): bool
            {
                return false;
            }

            public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource
            {
                return new DescribedResource($uri, null, []);
            }
        };

        $this->assertSame(
            'application/vnd.acting+json, application/ld+json;q=0.9, application/vnd.blind+json;q=0.8',
            new UpstreamAccept([$blind, HydraFormat::class])->value(),
        );
    }

    public function testConfiguredAcceptOverrides(): void
    {
        $this->assertSame('application/json', new UpstreamAccept(self::FORMATS, 'application/json')->value());
    }

    public function testRequestWithoutAcceptAsksForTheNegotiatedOne(): void
    {
        $sent = [];
        $inner = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent[] = $options['normalized_headers']['accept'] ?? [];

            return new MockResponse('{}');
        }, 'https://localhost');
        $client = new NegotiatingHttpClient($inner, new UpstreamAccept(self::FORMATS));

        $client->request('GET', '/books');
        $client->request('GET', '/openapi.json', ['headers' => ['Accept' => 'application/yaml']]);
        $client->request('GET', '/context', ['headers' => ['accept: application/ld+json']]);

        $this->assertSame([['Accept: '.self::NEGOTIATED], ['Accept: application/yaml'], ['accept: application/ld+json']], $sent);
    }
}
