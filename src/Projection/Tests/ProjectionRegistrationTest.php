<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\Projection\Bundle\Command\RebuildProjectionCommand;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Coordination\ProjectionActivatorInterface;
use Ultra\Projection\Coordination\ProjectionScalingPolicyInterface;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\MessageHandling\MessageHandlingProjectionActivator;
use Ultra\Projection\MessageHandling\WakeProjectionCoordinator;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionDefinition;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\ConfiguredProjectionActivator;
use Ultra\Projection\Tests\Support\ConfiguredProjectionScalingPolicy;
use Ultra\Projection\Tests\Support\InvalidMetadataTypeProjection;
use Ultra\Projection\Tests\Support\OtherStubProjection;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\RecordingMediator;
use Ultra\Projection\Tests\Support\RuntimeProjection;
use Ultra\Projection\Tests\Support\SecondaryRuntimeProjection;
use Ultra\Projection\Tests\Support\StubProjection;
use Ultra\Projection\Tests\Support\TestProjectionClass;
use Ultra\Projection\Tests\Support\ThirdStubProjection;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class ProjectionRegistrationTest extends ProjectionTestCase
{
    public function test_skipping_unconfigured_projection_entry_points_preserves_an_application_replacement(): void
    {
        $container = new ContainerBuilder();
        new ProjectionExtension()->build($container);
        $container->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container
            ->register(RebuildProjectionCommand::class, StandaloneApplicationCommand::class)
            ->setArguments(['app:worker'])
            ->addTag('console.command', ['command' => 'app:worker']);

        $container->compile();

        $commands = $container->get('console.command_loader');
        static::assertFalse($commands->has('projection:segment:list'));
        static::assertSame('app:worker', $commands->get('app:worker')->getName());
    }

    public function test_projection_owned_repositories_are_not_flushed_by_the_parent_composite(): void
    {
        require_once __DIR__ . '/Support/ProjectionModes.php';
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension())
            ->withClass(
                \Ultra\Projection\Tests\Support\OwnedProjectionRows::class,
                \Ultra\Projection\Tests\Support\OwnedPersistenceProjection::class,
            )
            ->withAlias('test.rows', \Ultra\Projection\Tests\Support\OwnedProjectionRows::class)
            ->withAlias('test.rebuilder', ProjectionRebuilder::class)
            ->withAlias('test.uow_runner', \Ultra\UnitOfWork\UnitOfWorkRunner::class)
            ->boot();
        $runner = $container->get('test.uow_runner');
        $rows = $container->get('test.rows');
        $container->get('test.rebuilder')->activate($container->projectionCatalog()->runtime('owned_projection'));
        $flushes = $rows->flushes;
        $store = $container->eventStore();
        static::assertInstanceOf(\Ultra\EventStore\EventStoreUnitOfWork::class, $store);
        $runner->run(function () use ($store, $rows): void {
            $store->append([self::courseCreatedEvent('c', 'projected')]);
            static::assertSame([], $rows->stored);
        });
        static::assertSame(['projected'], $rows->stored);
        static::assertSame([], $rows->pending);
        static::assertSame($flushes + 1, $rows->flushes);
        $runner->run(static function (): void {});
        static::assertSame($flushes + 1, $rows->flushes);
    }

    public function test_a_projection_implementing_unit_of_work_is_privately_owned(): void
    {
        require_once __DIR__ . '/Support/ProjectionModes.php';
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension())
            ->withClass(\Ultra\Projection\Tests\Support\ManagedBufferedModeProjection::class)
            ->withAlias('test.model', \Ultra\Projection\Tests\Support\ManagedBufferedModeProjection::class)
            ->withAlias('test.rebuilder', ProjectionRebuilder::class)
            ->withAlias('test.uow_runner', \Ultra\UnitOfWork\UnitOfWorkRunner::class)
            ->boot();
        $model = $container->get('test.model');
        $container->get('test.rebuilder')->activate($container->projectionCatalog()->runtime('mode_projection'));
        $clears = $model->clears;
        $container->get('test.uow_runner')->run(function () use ($container): void {
            $container->eventStore()->append([self::courseCreatedEvent('c', 'projected')]);
        });
        static::assertSame(['projected'], $model->names());
        static::assertSame($clears + 1, $model->clears);
    }

    public function test_two_projections_cannot_own_the_same_persistence_participant(): void
    {
        require_once __DIR__ . '/Support/ProjectionModes.php';
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('single owner');
        $this
            ->projectionUltraLight()
            ->withClass(
                \Ultra\Projection\Tests\Support\OwnedProjectionRows::class,
                \Ultra\Projection\Tests\Support\OwnedPersistenceProjection::class,
                \Ultra\Projection\Tests\Support\ConflictingPersistenceProjection::class,
            )
            ->boot();
    }

    public function test_invalid_handler_metadata_is_rejected_when_the_container_compiles(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must declare its second parameter as a non-nullable array passed by value');
        $this->projectionUltraLight()->withClass(InvalidMetadataTypeProjection::class)->boot();
    }

    public function test_compiled_projections_pass_metadata_to_handlers_that_declare_it(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withClass(TestProjectionClass::class)
            ->withAlias('test.projection', TestProjectionClass::class)
            ->boot();
        $projection = $container->get('test.projection');
        static::assertInstanceOf(TestProjectionClass::class, $projection);

        $metadata = ['correlation_id' => 'trace-1'];
        $container
            ->projectionCatalog()
            ->runtime('test_projection')
            ->apply(
                new StoredEvent(
                    'course.created',
                    ['courseId' => 'course-1', 'name' => 'Math'],
                    ['courseId' => 'course-1'],
                    metadata: $metadata,
                ),
            );

        static::assertSame(['created:course-1'], $projection->handled);
        static::assertSame([$metadata], $projection->courseMetadata);
    }

    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_a_mediator_registered_after_the_extension_receives_projection_wakeups(): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $mediator = new RecordingMediator();
        $container = $this
            ->projectionUltraLight()
            ->withClass(StubProjection::class)
            ->withService($mediator)
            ->withExtension(new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container->setAlias(MediatorInterface::class, RecordingMediator::class);
                }
            })
            ->boot();

        static::assertInstanceOf(MessageHandlingProjectionActivator::class, $container->projectionActivator());
        $container->eventStore()->append([new StoredEvent('projection.stubbed', [], ['id' => 'one'])]);

        static::assertCount(1, $mediator->messages);
        static::assertInstanceOf(WakeProjectionCoordinator::class, $mediator->messages[0]);
    }

    #[DataProvider('applicationConfigurationOrders')]
    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_application_activation_and_scaling_are_preserved_when_a_mediator_is_available(
        bool $before,
        bool $aliases,
    ): void {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $configuration = new class($aliases) implements ContainerExtension {
            public function __construct(
                private bool $aliases,
            ) {}

            public function build(ContainerBuilder $container): void
            {
                foreach ([
                    ProjectionActivatorInterface::class => ConfiguredProjectionActivator::class,
                    ProjectionScalingPolicyInterface::class => ConfiguredProjectionScalingPolicy::class,
                ] as $interface => $class) {
                    if ($this->aliases) {
                        $container->register($class, $class);
                        $container->setAlias($interface, $class);
                    } else {
                        $container->register($interface, $class);
                    }
                }
            }
        };
        $mediator = new RecordingMediator();
        $application = $this
            ->projectionUltraLight(extensionsBefore: $before ? [$configuration] : [])
            ->withClass(StubProjection::class)
            ->withService($mediator, MediatorInterface::class)
            ->withAlias('test.scaling_policy', ProjectionScalingPolicyInterface::class);
        if (!$before) {
            $application = $application->withExtension($configuration);
        }
        $container = $application->boot();
        /** @var ProjectionScalingPolicyInterface $scaling */
        $scaling = $container->get('test.scaling_policy');

        static::assertSame(3, $scaling->additionalWorkersRequested([]));
        $activator = $container->projectionActivator();
        static::assertInstanceOf(ConfiguredProjectionActivator::class, $activator);
        $container->eventStore()->append([new StoredEvent('projection.stubbed', [], ['id' => 'one'])]);
        static::assertSame(1, $activator->workSignals);
        static::assertSame([], $mediator->messages);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function applicationConfigurationOrders(): iterable
    {
        yield 'definitions before the extension' => [true, false];
        yield 'aliases before the extension' => [true, true];
        yield 'definitions after the extension' => [false, false];
        yield 'aliases after the extension' => [false, true];
    }

    public function test_registered_runtimes_and_definitions_are_addressable_by_projection_id(): void
    {
        $runtime = new ProjectionRuntime(new RuntimeProjection(), new UltraNormalizer());
        $secondaryRuntime = new ProjectionRuntime(new SecondaryRuntimeProjection(), new UltraNormalizer());
        $catalog = new ProjectionCatalog($runtime);

        $catalog->add($secondaryRuntime);

        static::assertSame($runtime, $catalog->runtime('runtime_projection'));
        static::assertSame($secondaryRuntime, $catalog->runtime('secondary_runtime_projection'));
        static::assertSame($runtime->definition(), $catalog->definition('runtime_projection'));
        static::assertSame(
            ['runtime_projection', 'secondary_runtime_projection'],
            array_map(
                static fn(ProjectionDefinition $definition): string => $definition->projectionId,
                $catalog->definitions(),
            ),
        );
    }

    public function test_unknown_projection_ids_are_rejected(): void
    {
        $catalog = new ProjectionCatalog();

        try {
            $catalog->runtime('missing_projection');
            static::fail('Expected runtime lookup to fail for an unknown projection.');
        } catch (\InvalidArgumentException $e) {
            static::assertStringContainsString('Unknown projection "missing_projection"', $e->getMessage());
        }

        try {
            $catalog->definition('missing_projection');
            static::fail('Expected definition lookup to fail for an unknown projection.');
        } catch (\InvalidArgumentException $e) {
            static::assertStringContainsString('Unknown projection "missing_projection"', $e->getMessage());
        }
    }

    /**
     * @param list<class-string> $classes
     * @param list<string> $expectedIds
     */
    #[DataProvider('discoveredProjections')]
    public function test_each_discovered_projection_has_one_runtime_and_definition(
        array $classes,
        array $expectedIds,
    ): void {
        $catalog = $this->projectionUltraLight()->withClass(...$classes)->boot()->projectionCatalog();

        static::assertSame($expectedIds, array_map(
            static fn(ProjectionRuntime $runtime): string => $runtime->projectionId(),
            $catalog->runtimes(),
        ));
        static::assertSame($expectedIds, array_map(
            static fn(ProjectionDefinition $definition): string => $definition->projectionId,
            $catalog->definitions(),
        ));
        foreach ($expectedIds as $id) {
            static::assertSame($catalog->runtime($id)->definition(), $catalog->definition($id));
            static::assertSame(['projection.stubbed'], $catalog->definition($id)->handledEventTypes());
        }
    }

    public static function discoveredProjections(): iterable
    {
        yield 'empty' => [[], []];
        yield 'one' => [
            [StubProjection::class],
            ['stub_projection'],
        ];
        yield 'several' => [
            [StubProjection::class, OtherStubProjection::class, ThirdStubProjection::class],
            ['stub_projection',     'other_stub_projection',    'third_stub_projection'],
        ];
    }

    #[DataProvider('backends')]
    public function test_the_assembled_event_store_records_activity_when_events_are_appended(string $backend): void
    {
        $fixture = $this->fixture($backend);
        if (null !== $fixture->connection) {
            $fixture->installRefreshStorage();
        }
        $implementation = null === $fixture->connection
            ? new InMemoryProjectionImplementation()
            : new PostgresProjectionImplementation($fixture->connection, $fixture->prefix);
        $ultra = $this->projectionUltraLight($fixture->store, $implementation);
        if (null !== $fixture->connection) {
            $ultra = $ultra->withService($fixture->connection, Connection::class);
        }
        $container = $ultra
            ->withService($fixture->transactions, \Ultra\Transaction\TransactionManager::class)
            ->withClass(StubProjection::class)
            ->boot();

        $eventStore = $container->eventStore();
        $eventStore->append([
            new StoredEvent(eventType: 'projection.stubbed', payload: [], domainIds: ['id' => 'stub-1']),
            new StoredEvent(eventType: 'projection.stubbed', payload: [], domainIds: ['id' => 'stub-1']),
        ]);

        $consumer = null === $fixture->connection
            ? $container->get('ultra.projection.refresh.consumer')
            : $container->get(\Ultra\MessageHandling\Async\QueueWorker::class);
        static::assertSame(1, $consumer->drain());
    }
}

final class StandaloneApplicationCommand extends Command {}
