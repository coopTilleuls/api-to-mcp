<?php

declare(strict_types=1);

namespace App\Command;

use App\Mercure\HubUnavailable;
use App\Mercure\ResourceChangePublisher;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('app:mcp:resource-changed', 'Tells the delegated subscriptions/listen streams watching a resource that it changed')]
final readonly class ResourceChangedCommand
{
    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        private ResourceChangePublisher $publisher,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('URI of the resource, as the listeners gave it')] string $uri): int
    {
        if (!$this->enabled) {
            $io->error('MCP_LISTEN_DELEGATION is off: no stream is delegated.');

            return Command::FAILURE;
        }

        try {
            $published = $this->publisher->changed($uri);
        } catch (HubUnavailable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('%d listener(s) notified.', $published));

        return Command::SUCCESS;
    }
}
