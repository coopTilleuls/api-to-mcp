<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use ApiToMcp\Mcp\Format\LinkHeader;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SameOriginHttpClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];
    private const int MAX_REDIRECTS = 5;

    /** @var array{scheme: string, host: string, port: int} */
    private readonly array $origin;

    public function __construct(HttpClientInterface $client, string $baseUri)
    {
        $this->client = $client;
        $origin = self::originOf($baseUri);
        if (null === $origin) {
            throw new InvalidArgumentException(\sprintf('The base URI "%s" is not an absolute http(s) URL.', $baseUri));
        }
        $this->origin = $origin;
    }

    /**
     * The inner client never follows a redirect: the Location of each one is checked against the origin before it is followed.
     *
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->assertAllowed($url);
        $redirectsLeft = min((int) ($options['max_redirects'] ?? self::MAX_REDIRECTS), self::MAX_REDIRECTS);
        $options['max_redirects'] = 0;

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use (&$method, &$options, &$redirectsLeft): \Generator {
            $status = $chunk->isFirst() ? $context->getStatusCode() : 0;
            if ($redirectsLeft <= 0 || !\in_array($status, [301, 302, 303, 307, 308], true)) {
                yield $chunk;

                return;
            }

            $location = $context->getHeaders()['location'][0] ?? null;
            if (null === $location) {
                yield $chunk;

                return;
            }

            $target = LinkHeader::absolute($location, (string) $context->getInfo('url'));
            $this->assertAllowed($target);
            --$redirectsLeft;

            if ((303 === $status && 'HEAD' !== $method) || ('POST' === $method && 307 > $status)) {
                $method = 'GET';
                unset($options['body'], $options['json']);
                $options['headers'] = self::withoutBodyHeaders($options['headers'] ?? []);
            }

            $context->replaceRequest($method, $target, $options);
        });
    }

    private function assertAllowed(string $url): void
    {
        if (!$this->isAllowed($url)) {
            throw new TransportException(\sprintf('Refusing to request "%s": it is not on the upstream origin "%s://%s:%d".', $url, $this->origin['scheme'], $this->origin['host'], $this->origin['port']));
        }
    }

    /**
     * @param array<int|string, mixed> $headers
     *
     * @return array<int|string, mixed>
     */
    private static function withoutBodyHeaders(array $headers): array
    {
        $kept = [];
        foreach ($headers as $name => $value) {
            $line = \is_int($name) ? (string) $value : $name;
            if (1 === preg_match('/^content-(?:type|length)\b/i', $line)) {
                continue;
            }
            $kept[$name] = $value;
        }

        return $kept;
    }

    private function isAllowed(string $url): bool
    {
        if (1 === preg_match('/[\x00-\x20\x7f\\\]/', $url)) {
            return false;
        }

        if (1 !== preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $url)) {
            return true;
        }

        return $this->origin === self::originOf($url);
    }

    /**
     * @return array{scheme: string, host: string, port: int}|null
     */
    private static function originOf(string $url): ?array
    {
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if (!isset(self::DEFAULT_PORTS[$scheme])) {
            return null;
        }

        return ['scheme' => $scheme, 'host' => strtolower($parts['host']), 'port' => $parts['port'] ?? self::DEFAULT_PORTS[$scheme]];
    }
}
