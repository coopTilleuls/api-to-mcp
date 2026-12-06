<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Auth\CurrentCaller;
use App\Auth\WithoutUpstreamAuthorization;
use App\JsonLd\Expander;
use App\JsonLd\HttpClientDocumentLoader;
use App\Mcp\AffordanceStore;
use App\Mcp\ApiDocumentation;
use App\Mcp\DiscoveryMode;
use App\Mcp\DiscoveryModeResolver;
use App\Mcp\DynamicToolRegistry;
use App\Mcp\Groups\ToolGroups;
use App\Mcp\HydraResponseParser;
use App\Mcp\RestoringRegistryDecorator;
use App\Mcp\StoredAffordance;
use Mcp\Server\Capability\Registry;
use Mcp\Server\Session\Session;
use Mcp\Server\Session\SessionStoreInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

final class DynamicToolRegistryTest extends TestCase
{
    public function testDiscoveredToolsCanBeRestoredAndUnregistered(): void
    {
        $sessionStore = $this->createStub(SessionStoreInterface::class);
        $store = new AffordanceStore($sessionStore, new RequestStack());
        $registry = new Registry();
        $dynamic = new DynamicToolRegistry($registry, $store);
        $affordance = new StoredAffordance('read_vehicle', 'Read vehicle', ['type' => 'object'], 'operation', '/vehicles/1', method: 'GET');

        self::assertTrue($dynamic->registerAffordance($affordance, new Session($sessionStore)));
        self::assertSame('read_vehicle', $registry->getTool('read_vehicle')->tool->name);
        self::assertFalse($dynamic->registerAffordance($affordance, new Session($sessionStore)));

        $restoredRegistry = new Registry();
        $restored = new RestoringRegistryDecorator($restoredRegistry, new DynamicToolRegistry($restoredRegistry, $store), new DiscoveryModeResolver(DiscoveryMode::Dynamic), self::toolGroups());
        self::assertTrue($restored->hasTool('read_vehicle'));
        self::assertSame('read_vehicle', $restored->getTool('read_vehicle')->tool->name);
        $restored->unregisterTool('read_vehicle');
        self::assertFalse($restored->hasTool('read_vehicle'));
    }

    private static function toolGroups(): ToolGroups
    {
        $http = new MockHttpClient();
        $expander = new Expander(new HttpClientDocumentLoader($http), 'https://localhost/');
        $cache = new ArrayAdapter();
        $credentials = new WithoutUpstreamAuthorization(new CurrentCaller(new TokenStorage()));

        return new ToolGroups($http, new ApiDocumentation($http, $expander, $cache, new NullLogger(), $credentials), $expander, new HydraResponseParser(), $cache, new NullLogger(), $credentials);
    }

    public function testInlineOperationSeenOnAnotherResourceExtendsItsAdvertisingResources(): void
    {
        $sessionStore = $this->createStub(SessionStoreInterface::class);
        $store = new AffordanceStore($sessionStore, new RequestStack());
        $dynamic = new DynamicToolRegistry(new Registry(), $store);
        $session = new Session($sessionStore);
        $lend = static fn (string $book): StoredAffordance => new StoredAffordance('lend_book', 'Lend', ['type' => 'object'], 'operation', method: 'POST', advertisedBy: [$book]);

        self::assertTrue($dynamic->registerAffordance($lend('/books/1'), $session));
        self::assertFalse($dynamic->registerAffordance($lend('/books/2'), $session));

        self::assertSame(['/books/1', '/books/2'], $store->get($session, 'lend_book')->advertisedBy);
    }
}
