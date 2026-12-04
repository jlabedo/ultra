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
use Ultra\Coordination\MessageHandling\MessageHandlingReadModelActivator;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Symfony\Command\ReadModelWorkerCommand;
use Ultra\Coordination\Symfony\CoordinationExtension;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\Events\Attribute\Event as EventType;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\ProjectionExecutionFilter;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\UnitOfWork\UnitOfWorkRunner;

/** @internal */
#[CoversClass(UltraBundle::class)]
final class ReadModelMaintenanceAssemblyTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_private_materialized_view_can_be_run_without_projection_infrastructure(bool $withEventStore): void
    {
        $builder = $this->applicationBuilder();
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

    public function test_one_queued_wake_projects_an_append_and_refreshes_the_dependent_view(): void
    {
        $builder = $this->applicationBuilder();
        $builder->register(EventStore::class, InMemoryEventStore::class)->setPublic(true);
        $builder->register(ProjectionImplementationInterface::class, InMemoryProjectionImplementation::class);
        $builder->register(ReportUpdated::class)->setAutoconfigured(true);
        $builder->register(ReportProjection::class)->setAutowired(true)->setAutoconfigured(true);
        $builder->setAlias('test.read_model_work', UnitOfWorkRunner::class)->setPublic(true);
        $builder->setAlias('test.read_model_queue', InMemoryQueue::class)->setPublic(true);
        $builder->setAlias('test.read_model_queue_worker', QueueWorker::class)->setPublic(true);
        $this->registerReport($builder);

        $container = $this->compile($builder);
        $eventStore = $container->get(EventStore::class);
        $work = $container->get('test.read_model_work');
        $queue = $container->get('test.read_model_queue');
        $worker = $container->get('test.read_model_queue_worker');
        $results = $container->get(ReportResults::class);
        $tracker = $container->get(InMemoryDirtyKeyTracker::class);
        static::assertInstanceOf(EventStore::class, $eventStore);
        static::assertInstanceOf(UnitOfWorkRunner::class, $work);
        static::assertInstanceOf(InMemoryQueue::class, $queue);
        static::assertInstanceOf(QueueWorker::class, $worker);
        static::assertInstanceOf(ReportResults::class, $results);
        static::assertInstanceOf(InMemoryDirtyKeyTracker::class, $tracker);

        $work->run(static fn() => $eventStore->append([
            new Event('wake.report.updated', ['account' => 'acme', 'label' => 'ready'], ['account' => 'acme']),
        ]));

        static::assertSame(1, $queue->count());
        static::assertSame([], $results->facts);
        static::assertSame([], $results->view);
        static::assertSame([], $tracker->pending());

        static::assertTrue($worker->processOne());

        static::assertSame(['acme' => 'ready'], $results->facts);
        static::assertSame(['acme' => 'ready'], $results->view);
        static::assertSame([], $tracker->pending());
        static::assertFalse($worker->processOne());
    }

    public function test_a_producer_can_wake_a_materialized_view_without_projections(): void
    {
        $builder = $this->applicationBuilder();
        $builder->setAlias('test.read_model_work', UnitOfWorkRunner::class)->setPublic(true);
        $builder->setAlias('test.read_model_activator', MessageHandlingReadModelActivator::class)->setPublic(true);
        $builder->setAlias('test.read_model_queue_worker', QueueWorker::class)->setPublic(true);
        $this->registerReport($builder);

        $container = $this->compile($builder);
        $work = $container->get('test.read_model_work');
        $activator = $container->get('test.read_model_activator');
        $worker = $container->get('test.read_model_queue_worker');
        $results = $container->get(ReportResults::class);
        $tracker = $container->get(InMemoryDirtyKeyTracker::class);
        static::assertInstanceOf(UnitOfWorkRunner::class, $work);
        static::assertInstanceOf(MessageHandlingReadModelActivator::class, $activator);
        static::assertInstanceOf(QueueWorker::class, $worker);
        static::assertInstanceOf(ReportResults::class, $results);
        static::assertInstanceOf(InMemoryDirtyKeyTracker::class, $tracker);

        $work->run(static function () use ($results, $tracker, $activator): void {
            $results->facts['acme'] = 'ready';
            $tracker->bump('reports', 'acme');
            $activator->signalWorkAvailable();
        });

        static::assertSame([], $results->view);
        static::assertTrue($worker->processOne());
        static::assertSame(['acme' => 'ready'], $results->view);
        static::assertSame([], $tracker->pending());
        static::assertFalse($worker->processOne());
    }

    private function applicationBuilder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.build_dir', dirname(__DIR__, 3) . '/var/read-model-maintenance-tests');
        $bundle = new UltraBundle();
        $bundle->build($builder);
        $builder->registerExtension($bundle->getContainerExtension());
        $builder->loadFromExtension('ultra');

        return $builder;
    }

    private function registerReport(ContainerBuilder $builder): void
    {
        $builder->register(ReportResults::class)->setPublic(true);
        $builder->register(InMemoryDirtyKeyTracker::class)->setPublic(true);
        $builder->register(InMemoryRefreshPublication::class);
        $builder
            ->register('report.worker', RefreshWorker::class)
            ->setArguments([
                new Reference(InMemoryDirtyKeyTracker::class),
                new Reference(InMemoryRefreshPublication::class),
            ]);
        $builder->register(ReportRefresh::class)->setAutowired(true)->setAutoconfigured(true);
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
final readonly class ReportRefresh implements RefreshHandler
{
    public function __construct(
        private ReportResults $results,
    ) {}

    public function prepare(PendingKey $marker): RefreshStep
    {
        $label = $this->results->facts[$marker->key] ?? null;

        return new RefreshStep(function () use ($marker, $label): void {
            if (null === $label) {
                unset($this->results->view[$marker->key]);

                return;
            }
            $this->results->view[$marker->key] = $label;
        }, $marker->counter);
    }
}

final class ReportResults
{
    /** @var array<string, string> */
    public array $facts = [];

    /** @var array<string, string> */
    public array $view = [];
}

#[EventType('wake.report.updated')]
final readonly class ReportUpdated
{
    public function __construct(
        public string $account,
        public string $label,
    ) {}
}

#[Projection('report_source', partitionBy: 'account')]
final readonly class ReportProjection
{
    public function __construct(
        private ReportResults $results,
        private InMemoryDirtyKeyTracker $viewTracker,
    ) {}

    #[ProjectionHandler]
    public function update(ReportUpdated $event): void
    {
        $this->results->facts[$event->account] = $event->label;
        $this->viewTracker->bump('reports', $event->account);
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
