<?php

declare(strict_types=1);

namespace ApiToMcp\Mcp\Groups;

use Mcp\Schema\JsonRpc\ResultInterface;

final readonly class ListGroupsResult implements ResultInterface
{
    /**
     * @param list<Group> $groups
     */
    public function __construct(
        public array $groups,
    ) {
    }

    /**
     * @return array{groups: list<Group>, ttlMs: int, cacheScope: string}
     */
    public function jsonSerialize(): array
    {
        return ['groups' => $this->groups, 'ttlMs' => 0, 'cacheScope' => 'private'];
    }
}
