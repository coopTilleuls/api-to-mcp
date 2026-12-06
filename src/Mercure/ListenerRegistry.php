<?php

declare(strict_types=1);

namespace App\Mercure;

/**
 * The gateway stores no listener: the hub knows who is connected, and each subscription carries the payload of the token its stream was opened with.
 */
final readonly class ListenerRegistry
{
    public function __construct(private Hub $hub)
    {
    }

    /**
     * @return list<Listener>
     *
     * @throws HubUnavailable
     */
    public function all(): array
    {
        return $this->listeners($this->hub->subscriptions());
    }

    /**
     * @throws HubUnavailable
     */
    public function find(ListenTopic $topic): ?Listener
    {
        return $this->listeners($this->hub->subscriptions($topic->toString()))[0] ?? null;
    }

    /**
     * @param list<array<string, mixed>> $subscriptions
     *
     * @return list<Listener>
     */
    private function listeners(array $subscriptions): array
    {
        $listeners = [];
        foreach ($subscriptions as $subscription) {
            $match = $subscription['match'] ?? null;
            $topic = \is_string($match) && 'exact' === ($subscription['match_type'] ?? null) ? ListenTopic::fromString($match) : null;
            if (null === $topic) {
                continue;
            }

            $payload = \is_array($subscription['payload'] ?? null) ? $subscription['payload'] : [];
            $uris = \is_array($payload['uris'] ?? null) ? array_values(array_filter($payload['uris'], \is_string(...))) : [];
            $listeners[] = new Listener($topic, $uris, \is_int($payload['iat'] ?? null) ? $payload['iat'] : 0);
        }

        return $listeners;
    }
}
