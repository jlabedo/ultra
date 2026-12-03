<?php

declare(strict_types=1);

namespace Ultra\Container\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Coordination\Attribute\MaterializedView;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Symfony\Command\ReadModelWorkerCommand;
use Ultra\Coordination\Symfony\CoordinationExtension;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\SymfonyBundle\UltraBundle;

/** @internal */
#[CoversClass(UltraBundle::class)]
final class ReadModelMaintenanceAssemblyTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_private_materialized_view_can_be_run_without_projection_infrastructure(bool $withEventStore): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.build_dir', dirname(__DIR__, 3) . '/var/read-model-maintenance-tests');
        $bundle = new UltraBundle();
        $bundle->build($builder);
        $builder->registerExtension($bundle->getContainerExtension());
        $builder->loadFromExtension('ultra');
        $builder->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        if ($withEventStore) {
            $builder->register(EventStore::class, InMemoryEventStore::class)->setPublic(true);
            $builder->setAlias('test.raw_event_store', EventStoreUnitOfWork::class . '.inner')->setPublic(true);
        }
        $this->registerReport($builder);

        $container = $this->compile($builder);
        if ($withEventStore) {
            $eventStore = $container->get(EventStore::class);
            static::assertInstanceOf(EventStoreUnitOfWork::class, $eventStore);
            $eventStore->append([new Event('account.reported', [], ['account' => 'acme'])]);
            $eventStore->flush();
            $rawEventStore = $container->get('test.raw_event_store');
            static::assertInstanceOf(InMemoryEventStore::class, $rawEventStore);
            $stored = $rawEventStore->load(StreamQuery::all(), Checkpoint::beginning());
            static::assertSame('account.reported', $stored->events[0]->eventType);
        } else {
            static::assertFalse($container->has(EventStore::class));
        }
        static::assertFalse($container->has(ReportRefresh::class));
        static::assertFalse($container->has(ReadModelCoordinator::class));
        static::assertFalse($container->has(ReadModelWorkerCommand::class));
        $commands = $container->get('console.command_loader');
        static::assertInstanceOf(CommandLoaderInterface::class, $commands);
        static::assertTrue($commands->has('ultra:read-model:run'));
        $reportTracker = $this->markReport($container);
        $command = new CommandTester($commands->get('ultra:read-model:run'));
        static::assertSame(Command::SUCCESS, $command->execute([
            '--once' => true,
            '--worker-id' => 'worker',
            '--max-steps' => '2',
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));
        static::assertStringContainsString('report: Progressed', $command->getDisplay());
        static::assertSame([], $reportTracker->pending());
    }

    public function test_declared_projections_share_one_entry_and_keep_their_execution_filter(): void
    {
        $builder = new ContainerBuilder();
        new UltraBundle([new CoordinationExtension(), new ProjectionExtension()])->build($builder);
        $builder->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $builder->register(EventStore::class, InMemoryEventStore::class);
        $builder->register(UltraNormalizer::class)->setArgument('$allowRuntimeGeneration', false);
        $builder->register(ProjectionImplementationInterface::class, InMemoryProjectionImplementation::class);
        $builder->register(FirstSourceProjection::class)->setAutoconfigured(true);
        $builder->register(SecondSourceProjection::class)->setAutoconfigured(true);
        $builder->register(ProjectionExecutionFilter::class, FirstSourceOnly::class);
        $this->registerReport($builder);
        $builder->setAlias('test.read_model_coordinator', ReadModelCoordinator::class)->setPublic(true);
        $builder->setAlias('test.projection_activity', ProjectionActivity::class)->setPublic(true);

        $container = $this->compile($builder);
        $commands = $container->get('console.command_loader');
        static::assertInstanceOf(CommandLoaderInterface::class, $commands);
        static::assertTrue($commands->has('ultra:read-model:run'));
        static::assertFalse($commands->has('ultra:projection:run'));
        $reportTracker = $this->markReport($container);
        $activity = $container->get('test.projection_activity');
        $activity->bump('first', 0);
        $activity->bump('second', 0);
        $coordinator = $container->get('test.read_model_coordinator');
        static::assertSame(
            [
                'ultra.projections' => MaintenanceResult::Progressed,
                'report' => MaintenanceResult::Progressed,
            ],
            $coordinator->run('worker', 2),
        );
        static::assertSame([], $reportTracker->pending());
        static::assertSame([], $activity->pendingInSegment('first', 0, 255));
        static::assertCount(1, $activity->pendingInSegment('second', 0, 255));
    }

    private function registerReport(ContainerBuilder $builder): void
    {
        $builder->register(InMemoryDirtyKeyTracker::class)->setPublic(true);
        $builder->register(InMemoryRefreshPublication::class);
        $builder
            ->register('report.worker', RefreshWorker::class)
            ->setArguments([
                new Reference(InMemoryDirtyKeyTracker::class),
                new Reference(InMemoryRefreshPublication::class),
            ]);
        $builder->register(ReportRefresh::class)->setAutoconfigured(true);
    }

    private function markReport(Container $container): InMemoryDirtyKeyTracker
    {
        $tracker = $container->get(InMemoryDirtyKeyTracker::class);
        static::assertInstanceOf(InMemoryDirtyKeyTracker::class, $tracker);
        $tracker->bump('reports', 'acme');

        return $tracker;
    }

    private function compile(ContainerBuilder $builder): Container
    {
        $builder->compile();
        $class = 'ReadModelMaintenanceContainer' . bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(), 'ultra-maintenance-');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, new PhpDumper($builder)->dump(['class' => $class]));
            require $file;

            return new $class();
        } finally {
            unlink($file);
        }
    }
}

#[MaterializedView('report', worker: 'report.worker')]
final class ReportRefresh implements RefreshHandler
{
    public function prepare(PendingKey $marker): RefreshStep
    {
        return new RefreshStep(static function (): void {}, $marker->counter);
    }
}

#[Projection('first', partitionBy: 'account')]
final class FirstSourceProjection {}

#[Projection('second', partitionBy: 'account')]
final class SecondSourceProjection {}

final class FirstSourceOnly implements ProjectionExecutionFilter
{
    public function isEnabled(string $projectionId): bool
    {
        return 'first' === $projectionId;
    }
}
