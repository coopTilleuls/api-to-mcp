<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\HubUnavailable;
use App\Mercure\HubUpdate;
use PHPUnit\Framework\TestCase;

final class HubTest extends TestCase
{
    public function testPublishesEachUpdateAsAPrivateUpdate(): void
    {
        $recorder = new RecordingHub();

        $published = $recorder->hub()->publish([new HubUpdate('urn:a', '{"a":1}'), new HubUpdate('urn:b', '', 'mercure-stream-end')]);

        $this->assertCount(2, $published);
        $this->assertSame(['topic' => 'urn:a', 'data' => '{"a":1}', 'private' => 'on'], array_diff_key($recorder->published[0], ['authorization' => 1]));
        $this->assertSame(['topic' => 'urn:b', 'data' => '', 'private' => 'on', 'type' => 'mercure-stream-end'], array_diff_key($recorder->published[1], ['authorization' => 1]));
        $this->assertMatchesRegularExpression('/^Authorization: Bearer [\w-]+\.[\w-]+\.[\w-]+$/', $recorder->published[0]['authorization']);
        $this->assertSame($recorder->published[0]['authorization'], $recorder->published[1]['authorization'], 'One token for the batch');
    }

    public function testCountsOnlyAcceptedUpdates(): void
    {
        $recorder = new RecordingHub();
        $recorder->publishStatus = 403;

        $this->assertSame([], $recorder->hub()->publish([new HubUpdate('urn:a', '{}')]));
    }

    public function testNothingToPublish(): void
    {
        $recorder = new RecordingHub();

        $this->assertSame([], $recorder->hub()->publish([]));
        $this->assertSame([], $recorder->published);
    }

    public function testReadsEverySubscription(): void
    {
        $recorder = new RecordingHub();
        $topic = $recorder->listener(1, ['https://api.example/books/1']);

        $subscriptions = $recorder->hub()->subscriptions();

        $this->assertSame($topic->toString(), $subscriptions[0]['match']);
        $this->assertSame(RecordingHub::URL.'/subscriptions', $recorder->reads[0]['url']);
        $this->assertStringStartsWith('Authorization: Bearer ', $recorder->reads[0]['authorization']);
    }

    public function testReadsTheSubscriptionsOfOneTopic(): void
    {
        $recorder = new RecordingHub();
        $recorder->listener(1, []);
        $topic = $recorder->listener(2, []);

        $subscriptions = $recorder->hub()->subscriptions($topic->toString());

        $this->assertCount(1, $subscriptions);
        $this->assertSame(RecordingHub::URL.'/subscriptions/exact/'.rawurlencode($topic->toString()), $recorder->reads[0]['url']);
    }

    public function testARefusedReadIsNotAnEmptyList(): void
    {
        $recorder = new RecordingHub();
        $recorder->readStatus = 403;

        $this->expectException(HubUnavailable::class);

        $recorder->hub()->subscriptions();
    }
}
