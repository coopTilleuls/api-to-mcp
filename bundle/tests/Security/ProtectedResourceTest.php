<?php

declare(strict_types=1);

namespace ApiToMcp\Tests\Security;

use ApiToMcp\Security\ProtectedResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProtectedResourceTest extends TestCase
{
    public function testTheUriIsKeptByteForByte(): void
    {
        $this->assertSame('HTTPS://GW.example.com:443/mcp/', new ProtectedResource('HTTPS://GW.example.com:443/mcp/')->uri);
    }

    #[DataProvider('metadataLocations')]
    public function testTheMetadataDocumentIsPathInsertedOnTheSameOrigin(string $uri, string $path, string $url): void
    {
        $resource = new ProtectedResource($uri);

        $this->assertSame($path, $resource->metadataPath());
        $this->assertSame($url, $resource->metadataUrl());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function metadataLocations(): iterable
    {
        yield 'path' => ['https://gw.example.com/mcp', '/.well-known/oauth-protected-resource/mcp', 'https://gw.example.com/.well-known/oauth-protected-resource/mcp'];
        yield 'port and nested path' => ['http://localhost:8080/t/acme/mcp', '/.well-known/oauth-protected-resource/t/acme/mcp', 'http://localhost:8080/.well-known/oauth-protected-resource/t/acme/mcp'];
        yield 'no path' => ['https://gw.example.com', '/.well-known/oauth-protected-resource', 'https://gw.example.com/.well-known/oauth-protected-resource'];
        yield 'root path' => ['https://gw.example.com/', '/.well-known/oauth-protected-resource', 'https://gw.example.com/.well-known/oauth-protected-resource'];
    }

    #[DataProvider('invalid')]
    public function testAnythingButAnAbsoluteHttpUriWithoutFragmentIsRefused(string $uri): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProtectedResource($uri);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'relative' => ['/mcp'];
        yield 'no scheme' => ['gw.example.com/mcp'];
        yield 'other scheme' => ['ftp://gw.example.com/mcp'];
        yield 'fragment' => ['https://gw.example.com/mcp#tools'];
        yield 'query' => ['https://gw.example.com/mcp?tenant=acme'];
        yield 'empty' => [''];
    }
}
