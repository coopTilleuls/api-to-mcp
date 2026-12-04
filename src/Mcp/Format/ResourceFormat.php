<?php

declare(strict_types=1);

namespace App\Mcp\Format;

use App\Mcp\DescribedResource;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * One upstream representation format the static tools understand. $body is the decoded JSON of a 2xx response,
 * null when the response is an error or not JSON.
 */
#[AutoconfigureTag]
interface ResourceFormat
{
    public function supports(ResponseInterface $response, \stdClass|array|null $body): bool;

    public function describe(string $uri, ResponseInterface $response, \stdClass|array|null $body): DescribedResource;
}
