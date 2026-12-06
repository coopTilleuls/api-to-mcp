<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\ListenerRegistry;
use App\Mercure\ResourceChangePublisher;
use PHPUnit\Framework\TestCase;

final class ResourceChangePublisherTest extends TestCase
{
    public function testEveryListenerOfTheUriGetsItsOwnFrame(): void
    {
        $recorder = new RecordingHub();
        $first = $recorder->listener(7, ['https://api.example/books/1']);
        $recorder->listener(8, ['https://api.example/books/2']);
        $third = $recorder->listener('7', ['https://api.example/books/2', 'https://api.example/books/1']);

        $published = $this->publisher($recorder)->changed('https://api.example/books/1');

        $this->assertSame(2, $published);
        $this->assertCount(1, $recorder->reads);
        $this->assertSame([$first->toString(), $third->toString()], array_column($recorder->published, 'topic'));
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"notifications/resources/updated","params":{"_meta":{"io.modelcontextprotocol/subscriptionId":7},"uri":"https://api.example/books/1"}}',
            $recorder->published[0]['data'],
        );
        $this->assertSame(
            '{"jsonrpc":"2.0","method":"notifications/resources/updated","params":{"_meta":{"io.modelcontextprotocol/subscriptionId":"7"},"uri":"https://api.example/books/1"}}',
            $recorder->published[1]['data'],
        );
        $this->assertSame('on', $recorder->published[0]['private']);
        $this->assertArrayNotHasKey('type', $recorder->published[0]);
    }

    public function testNobodyListens(): void
    {
        $recorder = new RecordingHub();
        $recorder->listener(1, ['https://api.example/books/2']);

        $this->assertSame(0, $this->publisher($recorder)->changed('https://api.example/books/1'));
        $this->assertSame([], $recorder->published);
    }

    public function testTheUriIsComparedAsGiven(): void
    {
        $recorder = new RecordingHub();
        $recorder->listener(1, ['https://api.example/books/1']);

        $this->assertSame(0, $this->publisher($recorder)->changed('/books/1'));
    }

    private function publisher(RecordingHub $recorder): ResourceChangePublisher
    {
        $hub = $recorder->hub();

        return new ResourceChangePublisher(new ListenerRegistry($hub), $hub);
    }
}
