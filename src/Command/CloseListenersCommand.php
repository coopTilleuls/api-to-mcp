<?php

declare(strict_types=1);

namespace App\Command;

use App\Mercure\HubUnavailable;
use App\Mercure\ListenCloser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('app:mcp:close-listeners', 'Ends the delegated subscriptions/listen streams with the result of their request')]
final readonly class CloseListenersCommand
{
    public function __construct(
        #[Autowire(env: 'bool:MCP_LISTEN_DELEGATION')]
        private bool $enabled,
        private ListenCloser $closer,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Only the streams opened at least that many seconds ago')] ?int $olderThan = null): int
    {
        if (!$this->enabled) {
            $io->error('MCP_LISTEN_DELEGATION is off: no stream is delegated.');

            return Command::FAILURE;
        }

        try {
            $closed = $this->closer->close($olderThan);
        } catch (HubUnavailable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('%d stream(s) ended.', $closed));

        return Command::SUCCESS;
    }
}
