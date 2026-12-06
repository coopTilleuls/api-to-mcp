<?php

declare(strict_types=1);

namespace App\Tests\Configuration;

use App\Configuration\RenamedVariableStillSet;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RenamedVariablesAtBootTest extends KernelTestCase
{
    private const array FORMER = ['HYDRA_API_BASE_URL', 'HYDRA_LEGACY_DISCOVERY'];

    protected function tearDown(): void
    {
        foreach (self::FORMER as $name) {
            unset($_SERVER[$name]);
        }
        parent::tearDown();
    }

    #[DataProvider('renamed')]
    public function testAVariableUnderItsFormerNameStopsTheBoot(string $former, string $value, string $current): void
    {
        $_SERVER[$former] = $value;

        $this->expectException(RenamedVariableStillSet::class);
        $this->expectExceptionMessage("{$former} is no longer read: set {$current}");

        self::bootKernel();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function renamed(): iterable
    {
        yield 'base URL' => ['HYDRA_API_BASE_URL', 'https://api.example.com', 'UPSTREAM_BASE_URL'];
        yield 'discovery mode' => ['HYDRA_LEGACY_DISCOVERY', 'static', 'MCP_LEGACY_DISCOVERY_MODE'];
    }
}
