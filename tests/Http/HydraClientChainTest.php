<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\CallerCredentialHttpClient;
use App\Http\SameOriginHttpClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

final class HydraClientChainTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['UPSTREAM_CREDENTIALS']);
        parent::tearDown();
    }

    public function testSameOriginCheckIsTheOutermostDecoratorAndTheCredentialIsAddedBelowIt(): void
    {
        $chain = [];
        for ($client = static::getContainer()->get('hydra.client'); null !== $client; $client = self::inner($client)) {
            $chain[] = $client::class;
        }

        $this->assertSame(SameOriginHttpClient::class, $chain[0]);
        $this->assertContains(CallerCredentialHttpClient::class, $chain);
    }

    public function testARefusedRequestNeverReachesTheCredentialDecorator(): void
    {
        $_SERVER['UPSTREAM_CREDENTIALS'] = json_encode(['gw-admin' => 'Bearer upstream-admin']);
        $requests = [];
        static::getContainer()->set('hydra.client.scoping', new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $url;

            return new MockResponse('{}');
        }, 'https://localhost'));
        static::getContainer()->get(RequestStack::class)->push(Request::create('/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer gw-admin']));

        try {
            static::getContainer()->get('hydra.client')->request('GET', 'http://169.254.169.254/latest/meta-data');
            $this->fail('The request to another origin must be refused.');
        } catch (TransportExceptionInterface) {
        }

        $this->assertSame([], $requests);
    }

    private static function inner(object $client): ?object
    {
        $reflection = new \ReflectionObject($client);

        return $reflection->hasProperty('client') ? $reflection->getProperty('client')->getValue($client) : null;
    }
}
