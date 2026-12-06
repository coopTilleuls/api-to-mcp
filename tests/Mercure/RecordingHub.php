<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Mercure\Hub;
use App\Mercure\HubTokenFactory;
use App\Mercure\ListenTopic;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RecordingHub
{
    public const string URL = 'http://php/.well-known/mercure';

    /** @var list<array{url: string, authorization: string}> */
    public array $reads = [];
    /** @var list<array<string, string>> */
    public array $published = [];
    public int $publishStatus = 200;
    public int $readStatus = 200;
    /** @var list<array<string, mixed>> */
    private array $subscriptions = [];

    /**
     * @param list<string> $uris
     */
    public function listener(int|string $id, array $uris, int $openedAt = 1800000000): ListenTopic
    {
        $topic = ListenTopic::forSubscription($id);
        $this->subscriptions[] = [
            'id' => '/.well-known/mercure/subscriptions/exact/'.rawurlencode($topic->toString()).'/urn%3Auuid%3A'.\count($this->subscriptions),
            'type' => 'subscription',
            'subscriber' => 'urn:uuid:'.\count($this->subscriptions),
            'match' => $topic->toString(),
            'match_type' => 'exact',
            'active' => true,
            'payload' => ['uris' => $uris, 'iat' => $openedAt],
        ];

        return $topic;
    }

    /**
     * @param array<string, mixed> $subscription
     */
    public function foreign(array $subscription): void
    {
        $this->subscriptions[] = $subscription;
    }

    public function hub(): Hub
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $authorization = implode('', array_filter($options['headers'], static fn (string $h): bool => str_starts_with($h, 'Authorization: ')));

            if ('GET' === $method) {
                $this->reads[] = ['url' => $url, 'authorization' => $authorization];
                $prefix = self::URL.'/subscriptions/exact/';
                $subscriptions = str_starts_with($url, $prefix)
                    ? array_values(array_filter($this->subscriptions, static fn (array $s): bool => ($s['match'] ?? null) === rawurldecode(substr($url, \strlen($prefix)))))
                    : $this->subscriptions;

                return new MockResponse(json_encode(['id' => '/.well-known/mercure/subscriptions', 'type' => 'subscriptions', 'subscriptions' => $subscriptions], \JSON_THROW_ON_ERROR), ['http_code' => $this->readStatus]);
            }

            parse_str($options['body'], $fields);
            $this->published[] = $fields + ['authorization' => $authorization];

            return new MockResponse('', ['http_code' => $this->publishStatus]);
        });

        return new Hub(self::URL, self::tokens(), $client);
    }

    public static function tokens(): HubTokenFactory
    {
        return new HubTokenFactory(self::URL, 'https://localhost', 'subscriber-key-subscriber-key-00', 'publisher-key-publisher-key-0000');
    }
}
