<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Mcp\Format;

use ApiToMcp\Mcp\DescribedResource;
use ApiToMcp\Mcp\Format\HalFormsFormat;
use ApiToMcp\Mcp\OperationDescription;
use ApiToMcp\Mcp\ResourceAction;
use ApiToMcp\Mcp\ResourceLink;
use ApiToMcp\Tests\Fixtures\CapturedResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Plain HAL captured from a third-party API whose links depend on the resource state and carry no method:
 * only OPTIONS tells a link to follow from a link that writes.
 */
class HalLinkProbeTest extends TestCase
{
    private const string ORIGIN = 'http://spring-orders:8080';
    private const array CAPTURE_HOST = ['http://127.0.0.1:18401' => self::ORIGIN];
    private const array ALLOW = [
        '/orders' => 'GET,HEAD,POST,OPTIONS',
        '/orders/1' => 'GET,HEAD,OPTIONS',
        '/orders/2' => 'GET,HEAD,OPTIONS',
        '/orders/2/cancel' => 'DELETE,OPTIONS',
        '/orders/2/complete' => 'PUT,OPTIONS',
    ];

    /** @var list<string> */
    private array $probed = [];

    public function testLinkAllowingOneWriteMethodBecomesAnActionNamedByItsRel(): void
    {
        $described = $this->describe('order-in-progress', '/orders/2');

        $this->assertSame('IN_PROGRESS', $described->resource->status);
        $this->assertSame(
            [['cancel', 'DELETE', self::ORIGIN . '/orders/2/cancel'], ['complete', 'PUT', self::ORIGIN . '/orders/2/complete']],
            array_map(static fn (ResourceAction $action): array => [$action->name, $action->method, $action->target], $described->actions),
        );
        $this->assertSame('{"type":"object","properties":{}}', json_encode($described->actions[0]->inputSchema));
        $this->assertSame('application/json', $described->actions[1]->encodingType);
        $this->assertSame([['rel' => 'orders', 'uri' => self::ORIGIN . '/orders']], self::links($described));
        $this->assertSame(['GET'], self::methods($described));
        $this->assertEqualsCanonicalizing(['/orders/2', '/orders', '/orders/2/cancel', '/orders/2/complete'], $this->probed);
    }

    public function testStateWithoutTheLinksHasNoAction(): void
    {
        $described = $this->describe('order-completed', '/orders/1');

        $this->assertSame('COMPLETED', $described->resource->status);
        $this->assertSame([], $described->actions);
        $this->assertSame([['rel' => 'orders', 'uri' => self::ORIGIN . '/orders']], self::links($described));
    }

    public function testOwnOperationsComeFromAllowAndEmbeddedMembersAreNotProbed(): void
    {
        $described = $this->describe('orders', '/orders');

        $this->assertSame(['GET', 'POST'], self::methods($described));
        $this->assertSame('application/json', $described->operation('POST')->encodingType);
        $this->assertSame([], $described->actions);
        $this->assertSame(['/orders'], $this->probed);
    }

    public function testProbeIsNotCached(): void
    {
        $format = $this->format();
        $this->describe('order-in-progress', '/orders/2', $format);
        $this->describe('order-in-progress', '/orders/2', $format);

        $this->assertCount(8, $this->probed);
    }

    #[DataProvider('unusableProbes')]
    public function testLinkStaysALinkWhenTheProbeDoesNotSingleOutAWrite(MockResponse|\Throwable $probe): void
    {
        $described = $this->describe('order-in-progress', '/orders/2', $this->format($probe));

        $this->assertSame([], $described->actions);
        $this->assertSame(['orders', 'cancel', 'complete'], array_column(self::links($described), 'rel'));
        $this->assertSame('GET', self::methods($described)[0]);
    }

    /**
     * @return iterable<string, array{MockResponse|\Throwable}>
     */
    public static function unusableProbes(): iterable
    {
        yield 'GET allowed' => [new MockResponse('', ['response_headers' => ['allow' => 'GET,HEAD,DELETE,OPTIONS']])];
        yield 'several write methods' => [new MockResponse('', ['response_headers' => ['allow' => 'PUT, DELETE']])];
        yield 'no Allow header' => [new MockResponse('')];
        yield 'OPTIONS refused' => [new MockResponse('', ['http_code' => 405, 'response_headers' => ['allow' => 'DELETE']])];
        yield 'OPTIONS failing' => [new MockResponse('', ['http_code' => 500])];
        yield 'transport error' => [new TransportException('Connection refused')];
    }

    public function testHalFormsCapturedFromAThirdPartyIsDescribedWithoutAnyProbe(): void
    {
        $origin = 'http://spring-hal:8080';
        $format = $this->format();

        $item = $this->describe('employee', '/employees/1', $format, 'HalFormsDefaultTemplates/', $origin);

        $this->assertSame($origin . '/employees/1', $item->uri);
        $this->assertSame(
            [['put', 'PUT', $origin . '/employees/1'], ['deleteEmployee', 'DELETE', $origin . '/employees/1']],
            array_map(static fn (ResourceAction $action): array => [$action->name, $action->method, $action->target], $item->actions),
        );
        $this->assertSame(['firstName', 'id', 'lastName', 'role'], array_keys($item->actions[0]->inputSchema['properties']));
        $this->assertSame([['rel' => 'employees', 'uri' => $origin . '/employees']], self::links($item));
        $this->assertSame(['GET'], self::methods($item));

        $collection = $this->describe('employees', '/employees', $format, 'HalFormsDefaultTemplates/', $origin, ['http://127.0.0.1:18400' => $origin]);

        $this->assertSame($origin . '/employees', $collection->uri);
        $this->assertSame([['post', 'POST', $origin . '/employees']], array_map(static fn (ResourceAction $action): array => [$action->name, $action->method, $action->target], $collection->actions));
        $this->assertCount(2, $collection->resource->_embedded->employees);
        $this->assertSame([], $this->probed);
    }

    private function format(MockResponse|\Throwable|null $probe = null): HalFormsFormat
    {
        return new HalFormsFormat(new MockHttpClient(function (string $method, string $url) use ($probe): MockResponse {
            $this->assertSame('OPTIONS', $method);
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $this->probed[] = $path;

            return match (true) {
                $probe instanceof \Throwable => throw $probe,
                null !== $probe => clone $probe,
                default => new MockResponse('', ['response_headers' => ['allow' => self::ALLOW[$path]]]),
            };
        }, self::ORIGIN));
    }

    /**
     * @param array<string, string> $replace
     */
    private function describe(string $capture, string $uri, ?HalFormsFormat $format = null, string $fixtures = 'HalStateDependentLinks/', string $origin = self::ORIGIN, array $replace = self::CAPTURE_HOST): DescribedResource
    {
        $format ??= $this->format();
        $response = new MockHttpClient(CapturedResponse::mock($fixtures . $capture, $replace), $origin)->request('GET', $uri);
        $body = json_decode($response->getContent());
        $this->assertTrue($format->supports($response, $body));

        return $format->describe($uri, $response, $body);
    }

    /**
     * @return list<string>
     */
    private static function methods(DescribedResource $described): array
    {
        return array_map(static fn (OperationDescription $operation): string => $operation->method, $described->operations);
    }

    /**
     * @return list<array<string, string>>
     */
    private static function links(DescribedResource $described): array
    {
        return array_map(static fn (ResourceLink $link): array => $link->toArray(), $described->links);
    }
}
