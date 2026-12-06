<?php

declare(strict_types=1);

namespace App\Mercure;

final readonly class ResourceChangePublisher
{
    public function __construct(private ListenerRegistry $listeners, private Hub $hub)
    {
    }

    /**
     * @return int the number of listeners the notification was published to
     *
     * @throws HubUnavailable
     */
    public function changed(string $uri): int
    {
        $updates = [];
        foreach ($this->listeners->all() as $listener) {
            if (\in_array($uri, $listener->uris, true)) {
                $updates[] = new HubUpdate($listener->topic->toString(), ListenFrames::resourceUpdated($listener->topic->id, $uri));
            }
        }

        return \count($this->hub->publish($updates));
    }
}
