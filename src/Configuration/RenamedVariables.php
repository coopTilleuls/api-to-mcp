<?php

declare(strict_types=1);

namespace App\Configuration;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A former name is refused even when the new one is set: .env always sets the new one,
 * so its presence does not tell a migrated deployment from a stale one.
 */
final readonly class RenamedVariables
{
    public function __construct(
        #[Autowire(env: 'default::HYDRA_API_BASE_URL')]
        ?string $baseUrl,
        #[Autowire(env: 'default::HYDRA_LEGACY_DISCOVERY')]
        ?string $legacyDiscovery,
    ) {
        foreach (['HYDRA_API_BASE_URL' => [$baseUrl, 'UPSTREAM_BASE_URL'], 'HYDRA_LEGACY_DISCOVERY' => [$legacyDiscovery, 'MCP_LEGACY_DISCOVERY_MODE']] as $former => [$value, $current]) {
            if (null !== $value && '' !== $value) {
                throw new RenamedVariableStillSet(\sprintf('%s is no longer read: set %s instead and remove %s.', $former, $current, $former));
            }
        }
    }
}
