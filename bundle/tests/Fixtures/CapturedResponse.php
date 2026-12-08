<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Fixtures;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A response captured from a third-party API: <name>.headers holds the status line and headers, <name>.body the body.
 */
final class CapturedResponse
{
    private const array HOP_BY_HOP = ['transfer-encoding', 'content-length', 'connection'];

    /**
     * @param array<string, string> $replace applied to the body, to move a capture to the host the test client uses
     */
    public static function mock(string $name, array $replace = []): MockResponse
    {
        $lines = preg_split('/\r?\n/', trim((string) file_get_contents(__DIR__ . "/{$name}.headers"))) ?: [];
        $status = (int) (explode(' ', (string) array_shift($lines))[1] ?? 0);

        $headers = [];
        foreach ($lines as $line) {
            [$header, $value] = array_map(trim(...), explode(':', $line, 2));
            if (!\in_array(strtolower($header), self::HOP_BY_HOP, true)) {
                $headers[strtolower($header)][] = $value;
            }
        }

        return new MockResponse(self::body($name, $replace), ['http_code' => $status, 'response_headers' => $headers]);
    }

    /**
     * @param array<string, string> $replace
     */
    public static function body(string $name, array $replace = []): string
    {
        return strtr((string) file_get_contents(__DIR__ . "/{$name}.body"), $replace);
    }

    /**
     * @return array<string, mixed> the JSON body of the captured request, from <name>.request
     */
    public static function requestPayload(string $name): array
    {
        $parts = preg_split('/\r?\n\r?\n/', (string) file_get_contents(__DIR__ . "/{$name}.request"), 2) ?: [];

        return json_decode($parts[1] ?? '', true, 512, \JSON_THROW_ON_ERROR);
    }
}
