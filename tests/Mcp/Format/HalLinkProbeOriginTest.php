<?php

declare(strict_types=1);

namespace App\Tests\Mcp\Format;

use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The probe of the wired format goes through api_to_mcp.upstream_client, whose same-origin check refuses a link to another host.
 */
class HalLinkProbeOriginTest extends KernelTestCase
{
    private const string ORIGIN = 'https://localhost';
    private const string ELSEWHERE = 'https://elsewhere.example/orders/2/cancel';

    public function testCrossOriginLinkIsNeverProbedAndStaysALink(): void
    {
        $probed = [];
        static::getContainer()->set('api_to_mcp.upstream_client.scoping', new MockHttpClient(static function (string $method, string $url) use (&$probed): MockResponse {
            $probed[] = [$method, $url];

            return new MockResponse('', ['response_headers' => ['allow' => match (true) {
                str_ends_with($url, '/complete') => 'PUT,OPTIONS',
                str_ends_with($url, '/cancel') => 'DELETE,OPTIONS',
                default => 'GET,HEAD,OPTIONS',
            }]]);
        }, self::ORIGIN));

        $response = new MockHttpClient(CapturedResponse::mock('HalStateDependentLinks/order-in-progress', [
            'http://spring-orders:8080/orders/2/cancel' => self::ELSEWHERE,
            'http://spring-orders:8080' => self::ORIGIN,
        ]), self::ORIGIN)->request('GET', '/orders/2');
        $body = json_decode($response->getContent());

        $described = static::getContainer()->get(HalFormsFormat::class)->describe('/orders/2', $response, $body);

        $this->assertSame(
            [['complete', 'PUT', self::ORIGIN . '/orders/2/complete']],
            array_map(static fn (ResourceAction $action): array => [$action->name, $action->method, $action->target], $described->actions),
        );
        $this->assertContains(['rel' => 'cancel', 'uri' => self::ELSEWHERE], array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links));
        $this->assertNotContains(['OPTIONS', self::ELSEWHERE], $probed);
        $this->assertContains(['OPTIONS', self::ORIGIN . '/orders/2/complete'], $probed);
    }
}
