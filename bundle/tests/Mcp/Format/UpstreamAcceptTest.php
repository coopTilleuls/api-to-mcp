<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Http\NegotiatingHttpClient;
use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\Format\HydraFormat;
use ApiToMcp\Mcp\Format\JsonApiFormat;
use ApiToMcp\Mcp\Format\OpenApiFormat;
use ApiToMcp\Mcp\Format\ResourceFormat;
use ApiToMcp\Mcp\Format\UpstreamAccept;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

class UpstreamAcceptTest extends TestCase
{
    private const array FORMATS = [HydraFormat::class, HalFormsFormat::class, JsonApiFormat::class, OpenApiFormat::class];
    private const string NEGOTIATED = 'application/ld+json, application/prs.hal-forms+json;q=0.9, application/hal+json;q=0.8, application/vnd.api+json;q=0.7, application/json;q=0.6, */*;q=0.1';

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
            'application/vnd.acting+json, application/ld+json;q=0.9, application/vnd.blind+json;q=0.8, */*;q=0.1',
            new UpstreamAccept([$blind, HydraFormat::class])->value(),
        );
    }

    public function testConfiguredAcceptOverrides(): void
    {
        $this->assertSame('application/json', new UpstreamAccept(self::FORMATS, 'application/json')->value());
    }

    public function testWildcardStaysLastAndNoListedMediaTypeTiesWithIt(): void
    {
        $many = new class implements ResourceFormat {
            public static function mediaTypes(): array
            {
                return array_fill_keys(array_map(static fn (int $i): string => \sprintf('application/vnd.many%d+json', $i), range(1, 12)), false);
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

        $parts = explode(', ', new UpstreamAccept([$many])->value());

        $this->assertSame('*/*;q=0.1', array_pop($parts));
        $this->assertCount(12, $parts);
        foreach ($parts as $part) {
            $this->assertStringNotContainsString('q=0.1', $part . ',');
            $this->assertGreaterThan(0.1, (float) (explode(';q=', $part)[1] ?? 1));
        }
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

        $this->assertSame([['Accept: ' . self::NEGOTIATED], ['Accept: application/yaml'], ['accept: application/ld+json']], $sent);
    }
}
