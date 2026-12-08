<?php

declare(strict_types=1);

namespace ApiToMcp\Security;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps exchanged tokens for as long as they, and the subject token they were issued for, are valid. A token whose lifetime
 * the authorization server did not tell is kept until {@see reset()}: for the request being served, in a long-running process.
 *
 * An entry belongs to one subject token, never to a subject: two tokens of one user may carry different rights.
 * The pool holds bearer tokens: give it one that stays in memory.
 */
final class CachedTokenExchange implements ResetInterface
{
    /** @var array<string, IssuedToken> */
    private array $untilReset = [];

    /**
     * @param int $margin seconds before its expiry at which a token is no longer served
     */
    public function __construct(
        private readonly TokenExchangeClient $client,
        private readonly CacheItemPoolInterface $pool,
        private readonly string $issuer,
        private readonly ClockInterface $clock = new Clock(),
        private readonly int $margin = 30,
    ) {
    }

    public function cached(#[\SensitiveParameter] string $subjectToken, TokenExchangeTarget $target): ?IssuedToken
    {
        $key = $this->key($subjectToken, $target);
        $entry = $this->pool->getItem($key)->get();
        if (!\is_array($entry) || $entry['until'] <= $this->clock->now()->getTimestamp()) {
            return $this->untilReset[$key] ?? null;
        }

        return new IssuedToken($entry['token'], $entry['until'] - $this->clock->now()->getTimestamp(), $entry['scope']);
    }

    /**
     * @throws SubjectTokenRefusedException
     * @throws TokenExchangeException
     */
    public function issue(#[\SensitiveParameter] string $subjectToken, \DateTimeInterface $subjectTokenExpiry, TokenExchangeTarget $target): IssuedToken
    {
        $issued = $this->client->exchange($subjectToken, $target->audience, $target->resource, $target->scope);
        unset($this->untilReset[$this->key($subjectToken, $target)]);

        if (null === $issued->expiresIn) {
            $this->untilReset[$this->key($subjectToken, $target)] = $issued;
        } else {
            $now = $this->clock->now()->getTimestamp();
            $lifetime = min($issued->expiresIn, $subjectTokenExpiry->getTimestamp() - $now) - $this->margin;

            if ($lifetime > 0) {
                $item = $this->pool->getItem($this->key($subjectToken, $target));
                $item->set(['token' => $issued->accessToken, 'scope' => $issued->scope, 'until' => $now + $lifetime]);
                $item->expiresAfter($lifetime);
                $this->pool->save($item);
            }
        }

        return $issued;
    }

    public function forget(#[\SensitiveParameter] string $subjectToken, TokenExchangeTarget $target): void
    {
        $this->pool->deleteItem($this->key($subjectToken, $target));
        unset($this->untilReset[$this->key($subjectToken, $target)]);
    }

    public function reset(): void
    {
        $this->untilReset = [];
    }

    private function key(#[\SensitiveParameter] string $subjectToken, TokenExchangeTarget $target): string
    {
        return 'token_exchange.' . hash('sha256', implode("\0", [$this->issuer, $subjectToken, $target->audience, $target->resource, $target->scope]));
    }
}
