<?php

declare(strict_types=1);

namespace App\Eval;

use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Result\ListToolsResult;
use Mcp\Server\Event\ErrorEvent;
use Mcp\Server\Event\RequestEvent;
use Mcp\Server\Event\ResponseEvent;
use Mcp\Server\Session\SessionInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Logs every MCP request and response, tool arguments included, as NDJSON in {evalDir}/{client}_{session}.ndjson
 * for the evaluation (eval/). Off unless MCP_EVAL_LOG is set: the arguments may hold anything a caller sent.
 */
#[AsEventListener(event: RequestEvent::class, method: 'onRequest')]
#[AsEventListener(event: ResponseEvent::class, method: 'onResponse')]
#[AsEventListener(event: ErrorEvent::class, method: 'onError')]
final class McpEvalLogger implements ResetInterface
{
    private const int PREVIEW_LENGTH = 500;

    /** @var array<string, string> session ID → client name */
    private array $clientNames = [];

    public function __construct(
        private readonly string $evalDir,
        private readonly bool $enabled,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $request = $event->getRequest();
        $sessionId = (string) $event->getSession()->getId();

        if ($request instanceof InitializeRequest) {
            $this->clientNames[$sessionId] = self::slugify($request->clientInfo->name);
        }

        $entry = $this->entry($sessionId, $event->getSession(), 'in', $request::getMethod());
        if ($request instanceof CallToolRequest) {
            $entry['tool'] = $request->name;
            $entry['arguments'] = $request->arguments;
        }

        $this->write($sessionId, $entry);
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $request = $event->getRequest();
        $sessionId = (string) $event->getSession()->getId();
        $entry = $this->entry($sessionId, $event->getSession(), 'out', $request::getMethod());
        $result = $event->getResponse()->result;

        if ($result instanceof ListToolsResult) {
            $names = [];
            foreach ($result->tools as $tool) {
                $names[] = $tool->name;
            }
            $entry['tool_count'] = \count($names);
            $entry['tool_names'] = $names;
        }

        if ($result instanceof CallToolResult) {
            $entry['tool'] = $request instanceof CallToolRequest ? $request->name : null;
            $entry['is_error'] = $result->isError;
            $texts = [];
            foreach ($result->content as $content) {
                $text = $content->jsonSerialize()['text'] ?? null;
                if (null !== $text && \strlen($text) > self::PREVIEW_LENGTH) {
                    $text = substr($text, 0, self::PREVIEW_LENGTH) . '…[truncated]';
                }
                $texts[] = $text;
            }
            $entry['content_preview'] = $texts;
        }

        $this->write($sessionId, $entry);
    }

    public function onError(ErrorEvent $event): void
    {
        if (!$this->enabled) {
            return;
        }

        $request = $event->getRequest();
        $error = $event->getError();
        $sessionId = (string) $event->getSession()->getId();

        $entry = $this->entry($sessionId, $event->getSession(), 'error', $request::getMethod());
        $entry['error_code'] = $error->code;
        $entry['error_message'] = $error->message;
        if ($request instanceof CallToolRequest) {
            $entry['tool'] = $request->name;
        }

        $this->write($sessionId, $entry);
    }

    public function reset(): void
    {
        $this->clientNames = [];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $sessionId, SessionInterface $session, string $direction, string $method): array
    {
        return [
            'ts' => new \DateTimeImmutable()->format('c'),
            'session' => $sessionId,
            'client' => $this->clientName($sessionId, $session),
            'direction' => $direction,
            'method' => $method,
        ];
    }

    /**
     * A FrankenPHP worker forgets the names between requests: the session, then the log file already written, give it back.
     */
    private function clientName(string $sessionId, SessionInterface $session): string
    {
        if (isset($this->clientNames[$sessionId])) {
            return $this->clientNames[$sessionId];
        }

        $clientInfo = $session->get('client_info');
        if (\is_array($clientInfo) && isset($clientInfo['name'])) {
            return $this->clientNames[$sessionId] = self::slugify($clientInfo['name']);
        }

        $files = is_dir($this->evalDir) ? glob($this->evalDir . '/*_' . $sessionId . '.ndjson') ?: [] : [];

        return isset($files[0]) ? $this->clientNames[$sessionId] = basename($files[0], '_' . $sessionId . '.ndjson') : 'unknown';
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function write(string $sessionId, array $entry): void
    {
        if (!is_dir($this->evalDir)) {
            mkdir($this->evalDir, 0o755, true);
        }

        $file = \sprintf('%s/%s_%s.ndjson', $this->evalDir, $entry['client'], $sessionId);

        file_put_contents($file, json_encode($entry, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) . "\n", \FILE_APPEND | \LOCK_EX);
    }

    private static function slugify(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9_-]/', '_', strtolower(trim($name)));
    }
}
