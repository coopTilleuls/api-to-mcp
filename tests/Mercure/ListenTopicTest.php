<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\ListenTopic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListenTopicTest extends TestCase
{
    /**
     * @return iterable<string, array{int|string}>
     */
    public static function ids(): iterable
    {
        yield 'int' => [42];
        yield 'string' => ['7-3'];
        yield 'numeric string' => ['42'];
    }

    #[DataProvider('ids')]
    public function testRoundTrip(int|string $id): void
    {
        $topic = ListenTopic::forSubscription($id);

        $parsed = ListenTopic::fromString($topic->toString());

        $this->assertNotNull($parsed);
        $this->assertSame($id, $parsed->id);
        $this->assertSame($topic->toString(), $parsed->toString());
    }

    public function testFormat(): void
    {
        $this->assertMatchesRegularExpression('/^urn:mcp:listen:[A-Za-z0-9_-]+:[0-9a-f]{32}$/', ListenTopic::forSubscription(1)->toString());
        $this->assertStringStartsWith('urn:mcp:listen:'.rtrim(strtr(base64_encode('"a"'), '+/', '-_'), '=').':', ListenTopic::forSubscription('a')->toString());
    }

    public function testTopicsAreUnique(): void
    {
        $this->assertNotSame(ListenTopic::forSubscription(1)->toString(), ListenTopic::forSubscription(1)->toString());
    }

    #[DataProvider('foreign')]
    public function testForeignTopicIsRejected(string $topic): void
    {
        $this->assertNull(ListenTopic::fromString($topic));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreign(): iterable
    {
        yield 'other urn' => ['urn:other:thing'];
        yield 'url' => ['https://example.com/books/1'];
        yield 'short nonce' => ['urn:mcp:listen:MQ:abc'];
        yield 'bad json' => ['urn:mcp:listen:'.rtrim(strtr(base64_encode('{'), '+/', '-_'), '=').':'.str_repeat('a', 32)];
        yield 'array id' => ['urn:mcp:listen:'.rtrim(strtr(base64_encode('[1]'), '+/', '-_'), '=').':'.str_repeat('a', 32)];
        yield 'empty' => [''];
    }
}
