<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\ListenCloser;
use App\Mercure\ListenerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class ListenCloserTest extends TestCase
{
    public function testEachListenerGetsTheResultOfItsRequestThenTheEndOfItsStream(): void
    {
        $recorder = new RecordingHub();
        $first = $recorder->listener(7, []);
        $second = $recorder->listener('abc', ['https://api.example/books/1']);

        $closed = $this->closer($recorder)->close();

        $this->assertSame(2, $closed);
        $this->assertSame([$first->toString(), $second->toString(), $first->toString(), $second->toString()], array_column($recorder->published, 'topic'));
        $this->assertSame('{"jsonrpc":"2.0","id":7,"result":{"resultType":"complete","_meta":{"io.modelcontextprotocol/subscriptionId":7}}}', $recorder->published[0]['data']);
        $this->assertSame('{"jsonrpc":"2.0","id":"abc","result":{"resultType":"complete","_meta":{"io.modelcontextprotocol/subscriptionId":"abc"}}}', $recorder->published[1]['data']);
        $this->assertArrayNotHasKey('type', $recorder->published[0]);
        $this->assertSame('mercure-stream-end', $recorder->published[2]['type']);
        $this->assertSame('mercure-stream-end', $recorder->published[3]['type']);
    }

    public function testOnlyTheStreamsOpenedLongEnoughAgo(): void
    {
        $recorder = new RecordingHub();
        $old = $recorder->listener(1, [], 1800000000);
        $recorder->listener(2, [], 1800000020);

        $closed = $this->closer($recorder)->close(olderThan: 25);

        $this->assertSame(1, $closed);
        $this->assertSame([$old->toString(), $old->toString()], array_column($recorder->published, 'topic'));
    }

    public function testAStreamWhoseResultWasRefusedIsNotEnded(): void
    {
        $recorder = new RecordingHub();
        $recorder->listener(1, []);
        $recorder->publishStatus = 503;

        $this->assertSame(0, $this->closer($recorder)->close());
        $this->assertCount(1, $recorder->published);
    }

    private function closer(RecordingHub $recorder): ListenCloser
    {
        $hub = $recorder->hub();

        return new ListenCloser(new ListenerRegistry($hub), $hub, new MockClock('@1800000030'));
    }
}
