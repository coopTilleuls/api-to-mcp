<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class CallerCredentialHttpClient implements HttpClientInterface
{
    use AsyncDecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly UpstreamAuthorization $credentials)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (self::carriesAuthorization($options) || null === $credential = $this->credentials->forCurrentCaller()) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        $options['headers'] = (array) ($options['headers'] ?? []);
        $options['headers']['Authorization'] = $credential;
        $renewed = false;

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, $options, $credential, &$renewed): \Generator {
            if ($chunk->isTimeout() || null !== $chunk->getInformationalStatus()) {
                yield $chunk;

                return;
            }

            if (!$renewed && $chunk->isFirst() && 401 === $context->getStatusCode() && null !== $other = $this->credentials->renew($credential)) {
                $renewed = true;
                $context->getResponse()->cancel();
                $options['headers']['Authorization'] = $other;
                $context->replaceRequest($method, $url, $options);

                return;
            }

            if ($chunk->isFirst()) {
                $context->passthru();
            }

            yield $chunk;
        });
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function carriesAuthorization(array $options): bool
    {
        if (isset($options['auth_bearer']) || isset($options['auth_basic'])) {
            return true;
        }

        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            $header = \is_string($name) ? $name : explode(':', (string) (\is_string($value) ? $value : ''), 2)[0];
            if (0 === strcasecmp(trim($header), 'Authorization')) {
                return true;
            }
        }

        return false;
    }
}
