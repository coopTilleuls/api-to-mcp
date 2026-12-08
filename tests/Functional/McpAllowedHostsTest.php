<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class McpAllowedHostsTest extends WebTestCase
{
    private KernelBrowser $browser;

    protected function tearDown(): void
    {
        unset($_SERVER['MCP_ALLOWED_HOSTS']);
        parent::tearDown();
    }

    public function testAForeignHostIsRefusedByDefault(): void
    {
        $this->request('gateway.example.com');

        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());
        $this->assertSame('Forbidden: Invalid Host header.', $this->browser->getResponse()->getContent());
    }

    #[DataProvider('localHosts')]
    public function testTheLocalHostsAreAcceptedByDefault(string $host): void
    {
        $this->request($host);

        $this->assertSame(200, $this->browser->getResponse()->getStatusCode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function localHosts(): iterable
    {
        yield 'localhost' => ['localhost'];
        yield 'localhost with a port' => ['localhost:8000'];
        yield 'ipv4 loopback' => ['127.0.0.1'];
        yield 'ipv6 loopback' => ['[::1]'];
    }

    public function testTheListedHostsAreAcceptedAndNoOther(): void
    {
        $_SERVER['MCP_ALLOWED_HOSTS'] = 'gateway.example.com, mcp.example.org';

        foreach (['gateway.example.com', 'mcp.example.org', 'GATEWAY.example.com:8443', 'localhost', '127.0.0.1'] as $host) {
            $this->request($host);
            $this->assertSame(200, $this->browser->getResponse()->getStatusCode(), $host);
        }

        $this->request('evil.example.net');
        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());
    }

    public function testASuffixOfAListedHostIsNotListed(): void
    {
        $_SERVER['MCP_ALLOWED_HOSTS'] = 'gateway.example.com';

        $this->request('evilgateway.example.com');
        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());

        $this->request('gateway.example.com.evil.net');
        $this->assertSame(403, $this->browser->getResponse()->getStatusCode());
    }

    #[DataProvider('unusableEntries')]
    public function testAnEntryThatIsNotAHostNameStopsTheBoot(string $setting): void
    {
        $_SERVER['MCP_ALLOWED_HOSTS'] = $setting;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('api_to_mcp.mcp.allowed_hosts');

        self::bootKernel();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableEntries(): iterable
    {
        yield 'with a port' => ['gateway.example.com:8443'];
        yield 'with a scheme' => ['https://gateway.example.com'];
        yield 'with a path' => ['gateway.example.com/mcp'];
        yield 'wildcard' => ['*'];
        yield 'wildcard among others' => ['gateway.example.com,*'];
    }

    private function request(string $host): void
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->request('POST', '/mcp', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/list',
            'HTTP_HOST' => $host,
        ], json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
                'io.modelcontextprotocol/clientInfo' => ['name' => 'phpunit-test', 'version' => '1.0'],
            ]],
        ], \JSON_THROW_ON_ERROR));
    }
}
