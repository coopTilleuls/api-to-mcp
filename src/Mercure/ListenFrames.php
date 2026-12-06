<?php

declare(strict_types=1);

namespace App\Mercure;

final class ListenFrames
{
    public const string END_EVENT = 'mercure-stream-end';

    private const string SUBSCRIPTION_ID = 'io.modelcontextprotocol/subscriptionId';

    /**
     * @param list<string> $uris
     */
    public static function acknowledged(int|string $id, array $uris): string
    {
        return self::encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/subscriptions/acknowledged',
            'params' => [
                '_meta' => [self::SUBSCRIPTION_ID => $id],
                'notifications' => [] === $uris ? new \stdClass() : ['resourceSubscriptions' => $uris],
            ],
        ]);
    }

    public static function resourceUpdated(int|string $id, string $uri): string
    {
        return self::encode([
            'jsonrpc' => '2.0',
            'method' => 'notifications/resources/updated',
            'params' => ['_meta' => [self::SUBSCRIPTION_ID => $id], 'uri' => $uri],
        ]);
    }

    public static function complete(int|string $id): string
    {
        return self::encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => ['resultType' => 'complete', '_meta' => [self::SUBSCRIPTION_ID => $id]],
        ]);
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function encode(array $message): string
    {
        return json_encode($message, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }
}
