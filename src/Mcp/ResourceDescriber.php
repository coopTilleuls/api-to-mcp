<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Format\ResourceFormat;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads a resource and describes what can be done with it, from the request alone: the first format
 * that supports the response describes it.
 */
final readonly class ResourceDescriber
{
    /**
     * @param iterable<ResourceFormat> $formats
     */
    public function __construct(
        #[Autowire(service: 'hydra.client')]
        private HttpClientInterface $hydraClient,
        #[AutowireIterator(ResourceFormat::class)]
        private iterable $formats,
    ) {
    }

    public function describe(string $uri): DescribedResource
    {
        $response = $this->hydraClient->request('GET', $uri);
        $content = $response->getContent(false);

        $body = null;
        $invalid = null;
        if ($response->getStatusCode() < 300) {
            try {
                $decoded = json_decode($content, false, 512, \JSON_THROW_ON_ERROR);
                $body = $decoded instanceof \stdClass || \is_array($decoded) ? $decoded : null;
            } catch (\JsonException $e) {
                $invalid = $e;
            }
        }

        foreach ($this->formats as $format) {
            if ($format->supports($response, $body)) {
                return $format->describe($uri, $response, $body);
            }
        }

        // a format may describe an error answer, so an HTTP error surfaces only now
        $response->getContent();
        if (null !== $invalid) {
            throw $invalid;
        }

        if (null === $body) {
            throw new \UnexpectedValueException("{$uri} did not answer a JSON object or array.");
        }

        return new DescribedResource($uri, $body, []);
    }
}
