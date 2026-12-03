<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;
use Ultra\Coordination\Symfony\Command\ReadModelWorkerCommand;

/** @internal */
#[CoversClass(ReadModelWorkerCommand::class)]
final class ReadModelWorkerCommandTest extends TestCase
{
    public function test_a_single_turn_reports_each_model_result(): void
    {
        $projection = $this->createMock(ReadModelMaintenance::class);
        $projection
            ->expects($this->once())
            ->method('run')
            ->with('scheduled-worker', 7)
            ->willReturn(MaintenanceResult::Progressed);
        $refresh = $this->createMock(ReadModelMaintenance::class);
        $refresh
            ->expects($this->once())
            ->method('run')
            ->with('scheduled-worker', 7)
            ->willReturn(MaintenanceResult::Retry);
        $command = new ReadModelWorkerCommand(new ReadModelCoordinator([
            'sources' => $projection,
            'results' => $refresh,
        ]));
        $tester = new CommandTester($command);

        static::assertSame('ultra:read-model:run', $command->getName());
        static::assertSame(Command::SUCCESS, $tester->execute([
            '--once' => true,
            '--worker-id' => 'scheduled-worker',
            '--max-steps' => '7',
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        static::assertStringContainsString('sources: Progressed', $tester->getDisplay());
        static::assertStringContainsString('results: Retry', $tester->getDisplay());
    }

    #[TestWith([1, null], 'native budget for a single model')]
    #[TestWith([2, 100], 'finite budget for a shared worker')]
    public function test_the_default_budget_depends_on_the_models(int $modelCount, ?int $maxSteps): void
    {
        $maintenance = $this->createMock(ReadModelMaintenance::class);
        $maintenance
            ->expects($this->exactly($modelCount))
            ->method('run')
            ->with((string) gethostname() . '-' . (string) getmypid(), $maxSteps)
            ->willReturn(MaintenanceResult::Idle);
        $models = ['first' => $maintenance];
        if (2 === $modelCount) {
            $models['second'] = $maintenance;
        }
        $tester = new CommandTester(new ReadModelWorkerCommand(new ReadModelCoordinator($models)));

        static::assertSame(Command::SUCCESS, $tester->execute(['--once' => true]));
        static::assertSame('', $tester->getDisplay());
    }

    #[TestWith(['--max-steps', '0'])]
    #[TestWith(['--max-steps', '1.5'])]
    #[TestWith(['--max-steps', '9223372036854775808'])]
    #[TestWith(['--worker-id', ' '])]
    public function test_invalid_options_are_rejected_before_starting_any_work(string $option, string $value): void
    {
        $maintenance = $this->createMock(ReadModelMaintenance::class);
        $maintenance->expects($this->never())->method('run');
        $tester = new CommandTester(new ReadModelWorkerCommand(new ReadModelCoordinator(['model' => $maintenance])));

        static::assertSame(Command::INVALID, $tester->execute(['--once' => true, $option => $value]));
        static::assertStringContainsString($option, $tester->getDisplay());
    }
}
