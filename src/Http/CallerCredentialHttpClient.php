<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class CallerCredentialHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly UpstreamAuthorization $credentials)
    {
        $this->client = $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $credential = $this->credentials->forCurrentCaller();
        if (null !== $credential && !self::carriesAuthorization($options)) {
            $options['headers'] = (array) ($options['headers'] ?? []);
            $options['headers']['Authorization'] = $credential;
        }

        return $this->client->request($method, $url, $options);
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
