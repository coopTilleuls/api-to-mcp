<?php

declare(strict_types=1);

namespace App\Mercure;

use Psr\Clock\ClockInterface;

final readonly class ListenCloser
{
    public function __construct(private ListenerRegistry $listeners, private Hub $hub, private ClockInterface $clock)
    {
    }

    /**
     * Ends delegated streams with the result of their subscriptions/listen request.
     *
     * @param int|null $olderThan only the streams opened at least that many seconds ago
     *
     * @return int the number of streams ended
     *
     * @throws HubUnavailable
     */
    public function close(?int $olderThan = null): int
    {
        $before = null === $olderThan ? \PHP_INT_MAX : $this->clock->now()->getTimestamp() - $olderThan;
        $results = [];
        foreach ($this->listeners->all() as $listener) {
            if ($listener->openedAt <= $before) {
                $results[] = new HubUpdate($listener->topic->toString(), ListenFrames::complete($listener->topic->id));
            }
        }

        // Two batches, never one: a batch is sent concurrently, and the end event must reach the hub after the result it closes.
        $ends = array_map(
            static fn (HubUpdate $result): HubUpdate => new HubUpdate($result->topic, '', ListenFrames::END_EVENT),
            $this->hub->publish($results),
        );

        return \count($this->hub->publish($ends));
    }
}
