<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\ListenerRegistry;
use PHPUnit\Framework\TestCase;

final class ListenerRegistryTest extends TestCase
{
    public function testListsTheListenersTheHubHolds(): void
    {
        $recorder = new RecordingHub();
        $first = $recorder->listener(7, ['https://api.example/books/1', 'https://api.example/books/2'], 1800000005);
        $recorder->listener('abc', []);

        $listeners = new ListenerRegistry($recorder->hub())->all();

        $this->assertCount(2, $listeners);
        $this->assertSame($first->toString(), $listeners[0]->topic->toString());
        $this->assertSame(7, $listeners[0]->topic->id);
        $this->assertSame(['https://api.example/books/1', 'https://api.example/books/2'], $listeners[0]->uris);
        $this->assertSame(1800000005, $listeners[0]->openedAt);
        $this->assertSame('abc', $listeners[1]->topic->id);
        $this->assertSame([], $listeners[1]->uris);
    }

    public function testIgnoresSubscriptionsThatAreNotListeners(): void
    {
        $recorder = new RecordingHub();
        $recorder->foreign(['match' => 'https://api.example/books/1', 'match_type' => 'exact', 'payload' => ['uris' => ['x']]]);
        $recorder->foreign(['match_type' => 'exact']);
        $recorder->foreign(['match' => 'urn:mcp:listen:MQ:00000000000000000000000000000000', 'match_type' => 'urlpattern']);

        $this->assertSame([], new ListenerRegistry($recorder->hub())->all());
    }

    public function testAPayloadTheGatewayDidNotWriteGivesNoUri(): void
    {
        $recorder = new RecordingHub();
        $topic = $recorder->listener(1, []);
        $recorder->foreign(['match' => $topic->toString(), 'match_type' => 'exact', 'payload' => ['uris' => ['ok', 3, ['nested']], 'iat' => 'soon']]);

        $listeners = new ListenerRegistry($recorder->hub())->all();

        $this->assertSame(['ok'], $listeners[1]->uris);
        $this->assertSame(0, $listeners[1]->openedAt);
    }

    public function testFindsOneListenerByItsTopic(): void
    {
        $recorder = new RecordingHub();
        $recorder->listener(1, ['https://api.example/a']);
        $topic = $recorder->listener(2, ['https://api.example/b']);

        $listener = new ListenerRegistry($recorder->hub())->find($topic);

        $this->assertSame(['https://api.example/b'], $listener?->uris);
        $this->assertStringEndsWith('/subscriptions/exact/'.rawurlencode($topic->toString()), $recorder->reads[0]['url']);
    }

    public function testFindsNothingForATopicNobodyHolds(): void
    {
        $recorder = new RecordingHub();
        $topic = $recorder->listener(1, []);
        $other = new RecordingHub();

        $this->assertNull(new ListenerRegistry($other->hub())->find($topic));
    }
}
