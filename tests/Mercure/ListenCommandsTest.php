<?php

declare(strict_types=1);

namespace App\Tests\Mercure;

use App\Command\CloseListenersCommand;
use App\Command\ResourceChangedCommand;
use App\Mercure\ListenCloser;
use App\Mercure\ListenerRegistry;
use App\Mercure\ResourceChangePublisher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ListenCommandsTest extends TestCase
{
    private RecordingHub $hub;

    protected function setUp(): void
    {
        $this->hub = new RecordingHub();
        $this->hub->listener(1, ['https://api.example/books/1'], 1800000000);
        $this->hub->listener(2, ['https://api.example/books/2'], 1800000020);
    }

    public function testResourceChanged(): void
    {
        $tester = $this->changed();

        $this->assertSame(Command::SUCCESS, $tester->execute(['uri' => 'https://api.example/books/1']));
        $this->assertStringContainsString('1 listener', $tester->getDisplay());
        $this->assertCount(1, $this->hub->published);
    }

    public function testResourceChangedDoesNothingWhenDelegationIsOff(): void
    {
        $tester = $this->changed(enabled: false);

        $this->assertSame(Command::FAILURE, $tester->execute(['uri' => 'https://api.example/books/1']));
        $this->assertSame([], $this->hub->reads);
    }

    public function testResourceChangedFailsWhenTheHubCannotBeRead(): void
    {
        $this->hub->readStatus = 500;

        $this->assertSame(Command::FAILURE, $this->changed()->execute(['uri' => 'https://api.example/books/1']));
    }

    public function testCloseEveryListener(): void
    {
        $tester = $this->close();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('2 stream', $tester->getDisplay());
        $this->assertCount(4, $this->hub->published);
    }

    public function testCloseTheOldListeners(): void
    {
        $tester = $this->close();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--older-than' => '25']));
        $this->assertStringContainsString('1 stream', $tester->getDisplay());
    }

    public function testCloseDoesNothingWhenDelegationIsOff(): void
    {
        $this->assertSame(Command::FAILURE, $this->close(enabled: false)->execute([]));
        $this->assertSame([], $this->hub->reads);
    }

    private function changed(bool $enabled = true): CommandTester
    {
        $hub = $this->hub->hub();

        return new CommandTester(new ResourceChangedCommand($enabled, new ResourceChangePublisher(new ListenerRegistry($hub), $hub)));
    }

    private function close(bool $enabled = true): CommandTester
    {
        $hub = $this->hub->hub();

        return new CommandTester(new CloseListenersCommand($enabled, new ListenCloser(new ListenerRegistry($hub), $hub, new MockClock('@1800000030'))));
    }
}
