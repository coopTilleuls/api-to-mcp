<?php

declare(strict_types=1);

namespace ApiToMcp\Http;

use ApiToMcp\Mcp\Format\UpstreamAccept;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class NegotiatingHttpClient implements HttpClientInterface
{
    use DecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly UpstreamAccept $accept)
    {
        $this->client = $client;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options['headers'] = (array) ($options['headers'] ?? []);
        foreach ($options['headers'] as $name => $value) {
            $header = \is_string($name) ? $name : explode(':', (string) (\is_string($value) ? $value : ''), 2)[0];
            if (0 === strcasecmp(trim($header), 'Accept')) {
                return $this->client->request($method, $url, $options);
            }
        }

        $options['headers']['Accept'] = $this->accept->value();

        return $this->client->request($method, $url, $options);
    }
}
