<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Configuration;

use ApiToMcp\Configuration\UpstreamBaseUrl;
use ApiToMcp\Configuration\UpstreamBaseUrlInvalid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UpstreamBaseUrlTest extends TestCase
{
    public function testEmptyIsRefused(): void
    {
        $this->expectException(UpstreamBaseUrlInvalid::class);
        $this->expectExceptionMessage('api_to_mcp.upstream.base_url is not set: set it to the base URL of the API the gateway serves, e.g. https://api.example.com.');

        new UpstreamBaseUrl('');
    }

    #[DataProvider('invalid')]
    public function testANonAbsoluteHttpUrlIsRefused(string $url): void
    {
        $this->expectException(UpstreamBaseUrlInvalid::class);
        $this->expectExceptionMessage(\sprintf('api_to_mcp.upstream.base_url must be an absolute http or https URL, got "%s".', $url));

        new UpstreamBaseUrl($url);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'no scheme' => ['not-a-url'];
        yield 'other scheme' => ['ftp://x'];
        yield 'relative' => ['/relative'];
        yield 'no host' => ['https://'];
    }

    public function testAnAbsoluteHttpsUrlIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        new UpstreamBaseUrl('https://api.example.com');
    }

    public function testAnAbsoluteHttpUrlWithAPortIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        new UpstreamBaseUrl('http://upstream:8080');
    }
}
