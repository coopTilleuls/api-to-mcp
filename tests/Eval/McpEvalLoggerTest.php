<?php

declare(strict_types=1);

namespace App\Tests\Eval;

use App\Eval\McpEvalLogger;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Schema\Tool;
use Mcp\Server\Event\RequestEvent;
use Mcp\Server\Event\ResponseEvent;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Session\Session;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class McpEvalLoggerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcp-eval-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testNothingIsWrittenWithoutTheOptIn(): void
    {
        new McpEvalLogger($this->dir, false)->onRequest(new RequestEvent(new ListToolsRequest(), new Session(new InMemorySessionStore())));

        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function testTheLogDirectoryIsNotWorldWritableAndToolNamesAreAList(): void
    {
        $session = new Session(new InMemorySessionStore());
        $tool = static fn (string $name): Tool => new Tool($name, null, ['type' => 'object'], null, null);

        new McpEvalLogger($this->dir, true)->onResponse(new ResponseEvent(new Response(1, new ListToolsResult(['read' => $tool('read'), 'invoke' => $tool('invoke')])), new ListToolsRequest(), $session));

        $this->assertSame(0, fileperms($this->dir) & 0o022);
        $line = json_decode((string) file_get_contents($this->dir . "/unknown_{$session->getId()}.ndjson"), true);
        $this->assertSame(['read', 'invoke'], $line['tool_names']);
    }

    public function testClientNamesAreForgottenOnReset(): void
    {
        $session = new Session(new InMemorySessionStore());
        $logger = new McpEvalLogger($this->dir, true);
        $logger->onRequest(new RequestEvent(new InitializeRequest('2025-06-18', new ClientCapabilities(), new Implementation('Alpha')), $session));

        $logger->reset();
        new Filesystem()->remove($this->dir);
        $logger->onRequest(new RequestEvent(new ListToolsRequest(), $session));

        $this->assertFileExists($this->dir . "/unknown_{$session->getId()}.ndjson");
    }
}
