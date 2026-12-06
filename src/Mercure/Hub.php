<?php

declare(strict_types=1);

namespace App\Mercure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class Hub
{
    private const array OPTIONS = ['timeout' => 3, 'max_duration' => 5, 'max_redirects' => 0];

    public function __construct(
        #[Autowire(env: 'MERCURE_URL')]
        private string $url,
        private HubTokenFactory $tokens,
        // Never hydra.client: it is bound to the upstream API, and the hub is not that.
        #[Autowire(service: 'http_client')]
        private HttpClientInterface $client,
    ) {
    }

    /**
     * Sends the updates concurrently: the order in which the hub receives them is not the order of the list.
     *
     * @param list<HubUpdate> $updates
     *
     * @return list<HubUpdate> the updates the hub accepted
     */
    public function publish(array $updates): array
    {
        if ([] === $updates) {
            return [];
        }

        // One token for the batch: it only travels from the gateway to its own hub, and the gateway holds the publisher key anyway.
        $token = $this->tokens->publisher('*');
        $responses = [];
        foreach ($updates as $update) {
            $responses[] = $this->client->request('POST', $this->url, ['auth_bearer' => $token, 'body' => $update->fields()] + self::OPTIONS);
        }

        $accepted = [];
        foreach ($responses as $index => $response) {
            try {
                $status = $response->getStatusCode();
            } catch (ExceptionInterface) {
                continue;
            }

            if ($status >= 200 && $status < 300) {
                $accepted[] = $updates[$index];
            }
        }

        return $accepted;
    }

    /**
     * @return list<array<string, mixed>> the subscriptions of the hub's subscription API, those of one topic when it is given
     */
    public function subscriptions(?string $topic = null): array
    {
        $path = null === $topic ? '/subscriptions' : '/subscriptions/exact/'.rawurlencode($topic);
        $resource = (parse_url($this->url, \PHP_URL_PATH) ?: '').$path;

        try {
            $response = $this->client->request('GET', $this->url.$path, ['auth_bearer' => $this->tokens->subscriber($resource)] + self::OPTIONS);
            if (200 !== $response->getStatusCode()) {
                throw new HubUnavailable(\sprintf('The hub answered %d to a read of its subscriptions.', $response->getStatusCode()));
            }
            $document = json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        } catch (ExceptionInterface|\JsonException $e) {
            throw new HubUnavailable('The subscriptions of the hub could not be read.', previous: $e);
        }

        $subscriptions = \is_array($document) ? ($document['subscriptions'] ?? null) : null;

        return \is_array($subscriptions) ? array_values(array_filter($subscriptions, \is_array(...))) : [];
    }
}
