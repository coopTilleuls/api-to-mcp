<?php

declare(strict_types=1);

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\ScopingHttpClient;

final class UpstreamTlsVerificationTest extends KernelTestCase
{
    private ?string $configured = null;

    protected function setUp(): void
    {
        $this->configured = $_SERVER['UPSTREAM_TLS_VERIFY'] ?? null;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['UPSTREAM_TLS_VERIFY'], $_ENV['UPSTREAM_TLS_VERIFY']);
        if (null !== $this->configured) {
            $_SERVER['UPSTREAM_TLS_VERIFY'] = $_ENV['UPSTREAM_TLS_VERIFY'] = $this->configured;
        }
        parent::tearDown();
    }

    #[DataProvider('settings')]
    public function testUpstreamCertificateIsVerifiedUnlessTurnedOff(?string $setting, bool $verified): void
    {
        unset($_SERVER['UPSTREAM_TLS_VERIFY'], $_ENV['UPSTREAM_TLS_VERIFY']);
        if (null !== $setting) {
            $_SERVER['UPSTREAM_TLS_VERIFY'] = $setting;
        }

        $options = self::scopedOptions(self::getContainer()->get('api_to_mcp.upstream_client'));

        $this->assertSame($verified, $options['verify_peer']);
        $this->assertSame($verified, $options['verify_host']);
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function settings(): iterable
    {
        yield 'unset' => [null, true];
        yield 'on' => ['true', true];
        yield 'off' => ['false', false];
    }

    public function testTheTestEnvironmentTurnsItOffForTheLocalSelfSignedApi(): void
    {
        $this->assertSame('false', $this->configured);
    }

    /**
     * @return array<string, mixed>
     */
    private static function scopedOptions(object $client): array
    {
        while (!$client instanceof ScopingHttpClient) {
            $client = new \ReflectionObject($client)->getProperty('client')->getValue($client);
        }

        return array_values(new \ReflectionObject($client)->getProperty('defaultOptionsByRegexp')->getValue($client))[0];
    }
}
