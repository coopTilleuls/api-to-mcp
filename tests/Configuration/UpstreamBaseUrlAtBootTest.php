<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use ApiToMcp\ApiToMcpBundle;
use ApiToMcp\Configuration\UpstreamBaseUrlInvalid;
use App\Kernel;
use PHPUnit\Framework\TestCase;

final class UpstreamBaseUrlAtBootTest extends TestCase
{
    /** @var array{mixed, mixed, string|false} */
    private array $previous;

    protected function setUp(): void
    {
        $this->previous = [$_SERVER['UPSTREAM_BASE_URL'] ?? null, $_ENV['UPSTREAM_BASE_URL'] ?? null, getenv('UPSTREAM_BASE_URL')];
        $this->setUpstream('');
    }

    // Dotenv fills $_SERVER and $_ENV without putenv(): each is put back as it was, or the tests after this one lose the variable.
    protected function tearDown(): void
    {
        [$server, $env, $process] = $this->previous;
        unset($_SERVER['UPSTREAM_BASE_URL'], $_ENV['UPSTREAM_BASE_URL']);
        if (null !== $server) {
            $_SERVER['UPSTREAM_BASE_URL'] = $server;
        }
        if (null !== $env) {
            $_ENV['UPSTREAM_BASE_URL'] = $env;
        }
        putenv(false === $process ? 'UPSTREAM_BASE_URL' : 'UPSTREAM_BASE_URL=' . $process);
    }

    public function testAnEmptyVariableStopsTheWebBoot(): void
    {
        $kernel = new class('test', true) extends Kernel {
            public function registerBundles(): iterable
            {
                foreach (parent::registerBundles() as $bundle) {
                    yield $bundle instanceof ApiToMcpBundle ? new class extends ApiToMcpBundle {
                        protected string $name = 'ApiToMcpBundle';

                        protected function checksUpstreamAtBoot(): bool
                        {
                            return true;
                        }
                    } : $bundle;
                }
            }
        };

        $this->expectException(UpstreamBaseUrlInvalid::class);
        $this->expectExceptionMessage('api_to_mcp.upstream.base_url is not set');

        $kernel->boot();
    }

    public function testTheCliBootsWithoutIt(): void
    {
        $this->expectNotToPerformAssertions();

        $kernel = new Kernel('test', true);
        $kernel->boot();
        $kernel->shutdown();
    }

    private function setUpstream(string $value): void
    {
        $_SERVER['UPSTREAM_BASE_URL'] = $_ENV['UPSTREAM_BASE_URL'] = $value;
        putenv('UPSTREAM_BASE_URL=' . $value);
    }
}
