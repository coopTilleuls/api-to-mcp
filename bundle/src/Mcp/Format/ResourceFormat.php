<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Format;

use ApiToMcp\Mcp\DescribedResource;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * One upstream representation format the static tools understand. $body is the decoded JSON of a 2xx response,
 * null when the response is an error or not JSON.
 */
#[AutoconfigureTag]
interface ResourceFormat
{
    /**
     * @return array<string, bool> the media types the format reads, the one it prefers first; true when a representation of that type says by itself what the resource allows right now
     */
    public static function mediaTypes(): array;

    /**
     * @param \stdClass|array<mixed>|null $body
     */
    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool;

    /**
     * @param \stdClass|array<mixed>|null $body
     */
    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource;
}
