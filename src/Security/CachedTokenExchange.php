<?php

declare(strict_types=1);

namespace App\Security;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;

/**
 * Keeps exchanged tokens for as long as they, and the subject token they were issued for, are valid.
 *
 * An entry belongs to one subject token, never to a subject: two tokens of one user may carry different rights.
 * The pool holds bearer tokens: give it one that stays in memory.
 */
final readonly class CachedTokenExchange
{
    /**
     * @param int $margin seconds before its expiry at which a token is no longer served
     */
    public function __construct(
        private TokenExchangeClient $client,
        private CacheItemPoolInterface $pool,
        private string $issuer,
        private ClockInterface $clock = new Clock(),
        private int $margin = 30,
    ) {
    }

    public function cached(#[\SensitiveParameter] string $subjectToken, TokenExchangeTarget $target): ?IssuedToken
    {
        $entry = $this->pool->getItem($this->key($subjectToken, $target))->get();
        if (!\is_array($entry) || $entry['until'] <= $this->clock->now()->getTimestamp()) {
            return null;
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

        if (null !== $issued->expiresIn) {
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
    }

    private function key(#[\SensitiveParameter] string $subjectToken, TokenExchangeTarget $target): string
    {
        return 'token_exchange.'.hash('sha256', implode("\0", [$this->issuer, $subjectToken, $target->audience, $target->resource, $target->scope]));
    }
}
