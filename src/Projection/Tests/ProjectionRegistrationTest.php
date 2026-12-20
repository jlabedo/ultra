<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\Container\ContainerExtension;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\InMemory\InMemoryProjectionImplementation;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionDefinition;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\InvalidMetadataTypeProjection;
use Ultra\Projection\Tests\Support\OtherStubProjection;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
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
            ->register(ProjectingEventStore::class, StandaloneApplicationCommand::class)
            ->setArguments(['app:worker'])
            ->addTag('console.command', ['command' => 'app:worker']);

        $container->compile();

        $commands = $container->get('console.command_loader');
        static::assertFalse($commands->has('ultra:projection:segments'));
        static::assertSame('app:worker', $commands->get('app:worker')->getName());
    }

    public function test_sql_appends_and_in_memory_projection_work_share_rollback_and_retry(): void
    {
        require_once __DIR__ . '/Support/ProjectionFixtures.php';
        $fixture = $this->fixture('postgres');
        $container = $this
            ->projectionUltraLight($fixture->store, new InMemoryProjectionImplementation())
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension())
            ->withService($fixture->transactions, \Ultra\Transaction\TransactionManager::class)
            ->withClass(\Ultra\Projection\Tests\Support\BufferedCourseProjection::class)
            ->withAlias('test.model', \Ultra\Projection\Tests\Support\BufferedCourseProjection::class)
            ->withAlias('test.unit', \Ultra\UnitOfWork\UnitOfWork::class)
            ->boot();
        $unit = $container->get('test.unit');
        $store = $container->eventStore();
        $worker = $container->get('ultra.projection.refresh.consumer');
        $worker->drain();

        $unit->run(static function () use ($unit, $store): void {
            $store->append([self::courseCreatedEvent('c', 'discarded')]);
            $unit->flush();
            $unit->markRollbackOnly();
        });
        static::assertFalse($worker->processOne());
        $unit->run(static fn() => $store->append([self::courseCreatedEvent('c', 'committed')]));
        $worker->drain();
        static::assertSame(['committed'], $container->get('test.model')->names());
    }

    public function test_two_projections_use_the_application_unit_of_work(): void
    {
        require_once __DIR__ . '/Support/ProjectionFixtures.php';
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension())
            ->withClass(
                \Ultra\Projection\Tests\Support\BufferedProjectionRows::class,
                \Ultra\Projection\Tests\Support\BufferedRowsProjection::class,
                \Ultra\Projection\Tests\Support\SecondBufferedRowsProjection::class,
            )
            ->withAlias('test.rows', \Ultra\Projection\Tests\Support\BufferedProjectionRows::class)
            ->withAlias('test.uow_runner', \Ultra\UnitOfWork\UnitOfWork::class)
            ->boot();
        $runner = $container->get('test.uow_runner');
        $rows = $container->get('test.rows');
        $flushes = $rows->flushes;
        $store = $container->eventStore();
        static::assertInstanceOf(\Ultra\EventStore\EventStoreUnitOfWork::class, $store);
        $runner->run(function () use ($store, $rows): void {
            $store->append([self::courseCreatedEvent('c', 'projected')]);
            static::assertSame([], $rows->stored);
        });
        static::assertSame([], $rows->stored);
        static::assertSame($flushes + 1, $rows->flushes);
        $worker = $container->get('ultra.projection.refresh.consumer');
        static::assertSame(4, $worker->drain());
        static::assertSame(['projected', 'second:projected'], $rows->stored);
        static::assertSame([], $rows->pending);
        static::assertSame($flushes + 3, $rows->flushes);
    }

    public function test_a_projection_implementing_unit_of_work_is_flushed_once_per_batch(): void
    {
        require_once __DIR__ . '/Support/ProjectionFixtures.php';
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension())
            ->withClass(\Ultra\Projection\Tests\Support\BufferedCourseProjection::class)
            ->withAlias('test.model', \Ultra\Projection\Tests\Support\BufferedCourseProjection::class)
            ->withAlias('test.uow_runner', \Ultra\UnitOfWork\UnitOfWork::class)
            ->boot();
        $model = $container->get('test.model');
        $clears = $model->clears;
        $container->get('test.uow_runner')->run(function () use ($container): void {
            $container->eventStore()->append([self::courseCreatedEvent('c', 'projected')]);
        });
        static::assertSame([], $model->names());
        static::assertSame($clears + 1, $model->clears);
        static::assertSame(2, $container->get('ultra.projection.refresh.consumer')->drain());
        static::assertSame(['projected'], $model->names());
        static::assertSame($clears + 2, $model->clears);
    }

    #[TestWith([false], 'explicitly synchronous')]
    #[TestWith([true], 'synchronous by default')]
    public function test_a_synchronous_projection_joins_the_application_flush(bool $inherited): void
    {
        require_once __DIR__ . '/Support/ProjectionFixtures.php';
        $modelClass = $inherited
            ? \Ultra\Projection\Tests\Support\BufferedCourseProjection::class
            : \Ultra\Projection\Tests\Support\SynchronousBufferedCourseProjection::class;
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new \Ultra\UnitOfWork\UnitOfWorkExtension(), new class($inherited) implements
                ContainerExtension {
                public function __construct(
                    private bool $inherited,
                ) {}

                public function build(ContainerBuilder $container): void
                {
                    $container->setParameter(
                        ProjectionExtension::DEFAULT_MODE_PARAMETER,
                        $this->inherited ? 'synchronous' : 'asynchronous',
                    );
                }
            })
            ->withClass($modelClass)
            ->withAlias('test.model', $modelClass)
            ->withAlias('test.uow_runner', \Ultra\UnitOfWork\UnitOfWork::class)
            ->boot();
        $model = $container->get('test.model');
        $clears = $model->clears;
        $container->get('test.uow_runner')->run(function () use ($container, $model): void {
            $container
                ->eventStore()
                ->append([
                    self::courseCreatedEvent('c', 'projected'),
                    self::courseCreatedEvent('d', 'also projected'),
                ]);
            self::assertSame([], $model->names());
        });
        self::assertSame(['projected', 'also projected'], $model->names());
        self::assertSame($clears + 1, $model->clears);
        $container->get('ultra.projection.refresh.consumer')->drain();
        self::assertSame(['projected', 'also projected'], $model->names());
        self::assertSame($clears + 1, $model->clears);
    }

    public function test_invalid_handler_metadata_is_rejected_when_the_container_compiles(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must declare its second parameter as a non-nullable array or');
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

    public function test_an_append_only_resolves_definitions_with_matching_events_and_partitions(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withClass(StubProjection::class, RuntimeProjection::class)
            ->withAlias('test.stub_definition', 'ultra.projection.definition.' . StubProjection::class)
            ->withAlias('test.course_definition', 'ultra.projection.definition.' . RuntimeProjection::class)
            ->withAlias('test.stub_model', StubProjection::class)
            ->boot();

        $store = $container->eventStore();
        static::assertFalse($container->initialized('test.stub_definition'));
        $store->append([
            new StoredEvent('course.created', [], ['other' => 'one']),
            new StoredEvent('projection.stubbed', [], ['id' => 'two']),
        ]);
        static::assertTrue($container->initialized('test.stub_definition'));
        static::assertFalse($container->initialized('test.course_definition'));
        static::assertFalse($container->initialized('test.stub_model'));

        $catalog = $container->projectionCatalog();
        static::assertSame($container->get('test.stub_definition'), $catalog->runtime('stub_projection')->definition());
        static::assertTrue($container->initialized('test.stub_model'));
        static::assertFalse($container->initialized('test.course_definition'));
    }

    public function test_replacing_a_projection_removes_its_old_routes_and_preserves_other_subscribers(): void
    {
        $catalog = $this
            ->projectionUltraLight()
            ->withClass(StubProjection::class, OtherStubProjection::class)
            ->boot()
            ->projectionCatalog();
        $course = ProjectionDefinition::fromClass(RuntimeProjection::class);
        $definition = new ProjectionDefinition('stub_projection', 'courseId', null, [
            'course.created' => $course->handlerFor('course.created'),
        ]);
        $replacement = new ProjectionRuntime(new RuntimeProjection(), new UltraNormalizer(), $definition);
        $catalog->add($replacement);

        static::assertSame(['other_stub_projection' => 'id'], $catalog->routesFor('projection.stubbed'));
        static::assertSame(['stub_projection' => 'courseId'], $catalog->routesFor('course.created'));
        static::assertSame($replacement, $catalog->runtime('stub_projection'));
        static::assertSame($definition, $catalog->definitions()[0]);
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
            : new PostgresProjectionImplementation($fixture->connection);
        $ultra = $this->projectionUltraLight($fixture->store, $implementation);
        if (null !== $fixture->connection) {
            $ultra = $ultra->withService($fixture->connection, Connection::class);
        }
        $container = $ultra
            ->withService($fixture->transactions, \Ultra\Transaction\TransactionManager::class)
            ->withClass(StubProjection::class)
            ->withAlias('test.refresh_tracking', RefreshTracking::class)
            ->boot();

        $eventStore = $container->eventStore();
        $tracking = $container->get('test.refresh_tracking');
        $family = 'stub_projection';
        $capture = $tracking->capture(fn() => $eventStore->append([
            new StoredEvent(eventType: 'projection.stubbed', payload: [], domainIds: ['id' => 'stub-1']),
            new StoredEvent(eventType: 'projection.stubbed', payload: [], domainIds: ['id' => 'stub-1']),
        ]), expect: [$family]);
        static::assertNotNull($capture->receipt);
        static::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 0));

        $consumer = null === $fixture->connection
            ? $container->get('ultra.projection.refresh.consumer')
            : $container->get(\Ultra\CacheRefresh_Postgres\RefreshWorker::class);
        static::assertTrue($consumer->processOne());
        static::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 0));
        static::assertSame(1, $consumer->drain());
    }
}

final class StandaloneApplicationCommand extends Command {}
