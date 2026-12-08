<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use ApiToMcp\ApiToMcpBundle;
use ApiToMcp\Configuration\UpstreamBaseUrlInvalid;
use App\Kernel;
use PHPUnit\Framework\TestCase;

final class UpstreamBaseUrlAtBootTest extends TestCase
{
    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv('UPSTREAM_BASE_URL');
        $this->setUpstream('');
    }

    protected function tearDown(): void
    {
        $this->setUpstream(false === $this->previous ? null : $this->previous);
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
        $this->expectExceptionMessage('UPSTREAM_BASE_URL is not set');

        $kernel->boot();
    }

    public function testTheCliBootsWithoutIt(): void
    {
        $this->expectNotToPerformAssertions();

        $kernel = new Kernel('test', true);
        $kernel->boot();
        $kernel->shutdown();
    }

    private function setUpstream(?string $value): void
    {
        if (null === $value) {
            unset($_SERVER['UPSTREAM_BASE_URL'], $_ENV['UPSTREAM_BASE_URL']);
            putenv('UPSTREAM_BASE_URL');

            return;
        }

        $_SERVER['UPSTREAM_BASE_URL'] = $_ENV['UPSTREAM_BASE_URL'] = $value;
        putenv('UPSTREAM_BASE_URL=' . $value);
    }
}
