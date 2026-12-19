<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Dbal\Connection as SqlConnection;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\PostgresEventStoreHStore;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\MappedTable\Attribute\DefineQueryGuard;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\MappedTable\RowMapping;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Postgres_DBAL\Pipeline;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\RunnerCourseCreated;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalUnitOfWork;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
#[CoversNamespace('Ultra\\MappedTable')]
final class MappedProjectionPersistenceTest extends ProjectionTestCase
{
    /** @return iterable<string, array{class-string<CompiledMappedProjection>, bool}> */
    public static function projectionModes(): iterable
    {
        yield 'asynchronous' => [CompiledMappedProjection::class, false];
        yield 'synchronous' => [SynchronousCompiledMappedProjection::class, true];
    }

    /** @param class-string<CompiledMappedProjection> $projection */
    #[DataProvider('projectionModes')]
    public function test_shared_projection_work_flushes_and_clears_its_buffers_after_failure(
        string $projection,
        bool $synchronous,
    ): void {
        $fixture = $this->fixture('postgres');
        $connection = $fixture->connection;
        assert(null !== $connection);
        $fixture->registerReadModel('mapped_projection_details');
        $fixture->registerReadModel('mapped_projection_courses');
        $fixture->registerReadModel('mapped_projection_application');
        $connection->executeStatement(
            'CREATE TEMP TABLE mapped_projection_courses (id TEXT PRIMARY KEY, name TEXT NOT NULL)',
        );
        $connection->executeStatement(<<<'SQL'
            CREATE TEMP TABLE mapped_projection_details (
                course_id TEXT REFERENCES mapped_projection_courses (id), id TEXT, PRIMARY KEY (course_id, id)
            )
            SQL);
        $connection->executeStatement('CREATE TEMP TABLE mapped_projection_application (id TEXT PRIMARY KEY)');
        $names = static fn(): array => $connection->fetchFirstColumn(
            'SELECT name FROM mapped_projection_courses ORDER BY id',
        );
        $container = $this
            ->projectionUltraLight(
                $fixture->store,
                new PostgresProjectionImplementation($connection),
                extensionsBefore: [
                    new SchemaExtension(),
                    new MappedTableExtension(),
                ],
            )
            ->withExtension(new UnitOfWorkExtension())
            ->withService($connection, Connection::class)
            ->withService(new DbalTransactionManager($connection), TransactionManager::class)
            ->withService(
                new PostgresMappedTableAdapter(new DoctrineConnection($connection)),
                MappedTableAdapter::class,
            )
            ->withClass(
                $projection,
                ProjectionCourseRows::class,
                ProjectionTablesSchema::class,
                ApplicationMappedProjectionRows::class,
            )
            ->withAlias('test.application_rows', ProjectionTablesSchema::APPLICATION)
            ->withAlias('test.projection_rows', ProjectionTablesSchema::COURSES)
            ->withAlias('test.runner', UnitOfWork::class)
            ->withAlias('test.dbal', DbalUnitOfWork::class)
            ->withAlias('test.direct_store', EventStoreUnitOfWork::class . '.inner')
            ->boot();
        $applicationRows = $container->get('test.application_rows');
        $projectionRows = $container->get('test.projection_rows');
        $runner = $container->get('test.runner');
        static::assertSame($runner, $container->get('test.dbal'));
        static::assertInstanceOf(DbalUnitOfWork::class, $runner);
        static::assertSame($connection, $runner->connection());
        $worker = $container->get(\Ultra\CacheRefresh_Postgres\RefreshWorker::class);
        $store = $container->eventStore();

        $runner->run(static fn() => $applicationRows->withKey('app')->insert());
        static::assertSame(['app'], $connection->fetchFirstColumn('SELECT id FROM mapped_projection_application'));
        static::assertSame([], $names());

        $runner->run(static function () use ($store): void {
            $store->append([
                self::courseCreatedEvent('a', 'first'),
                self::courseCreatedEvent('a', 'history'),
            ]);
        });
        static::assertSame($synchronous ? ['history'] : [], $names());
        $worker->drain();
        static::assertSame(['history'], $names());

        $runner->run(static fn() => $store->append([self::courseCreatedEvent('b', 'buffered')]));
        $directStore = $container->get('test.direct_store');
        $directStore->append([self::courseCreatedEvent('c', 'direct')]);
        static::assertSame(['app'], $connection->fetchFirstColumn('SELECT id FROM mapped_projection_application'));
        static::assertSame($synchronous ? ['history', 'buffered', 'direct'] : ['history'], $names());
        $worker->drain();
        static::assertSame(['history', 'buffered', 'direct'], $names());

        $connection->executeStatement(
            "ALTER TABLE mapped_projection_courses ADD CONSTRAINT reject_retry CHECK (name <> 'retry')",
        );
        $checkpoint = static fn(): string => $connection->fetchOne(
            "SELECT encode(cursor, 'hex') FROM cache_refresh_work",
        );
        $beforeFailure = $checkpoint();
        $retry = self::courseCreatedEvent('d', 'retry');
        if ($synchronous) {
            try {
                $runner->run(static function () use ($store, $retry, $applicationRows): void {
                    $applicationRows->withKey('must-roll-back')->insert();
                    $store->append([$retry]);
                });
                self::fail('Expected the projection flush to fail.');
            } catch (DatabaseException $failure) {
                static::assertSame('23514', $failure->sqlState);
                static::assertCount(4, $fixture->store->load(StreamQuery::all())->events);
            }
        } else {
            $directStore->append([$retry]);
            static::assertTrue($worker->processOne());
            static::assertSame(1, (int) $connection->fetchOne('SELECT failures FROM cache_refresh_request'));
            static::assertCount(5, $fixture->store->load(StreamQuery::all())->events);
        }
        static::assertFalse($applicationRows->hasPendingChanges());
        static::assertSame(['app'], $connection->fetchFirstColumn('SELECT id FROM mapped_projection_application'));
        static::assertSame($beforeFailure, $checkpoint());
        static::assertFalse($projectionRows->hasPendingChanges());
        static::assertSame(['history', 'buffered', 'direct'], $names());

        $connection->executeStatement('ALTER TABLE mapped_projection_courses DROP CONSTRAINT reject_retry');
        if ($synchronous) {
            $runner->run(static fn() => $store->append([$retry]));
        } else {
            $connection->executeStatement("UPDATE cache_refresh_request SET retry_at = '-infinity'");
            static::assertTrue($worker->processOne());
        }
        static::assertSame(['history', 'buffered', 'direct', 'retry'], $names());
        static::assertSame($beforeFailure, $checkpoint());
        static::assertTrue($worker->processOne());
        static::assertNotSame($beforeFailure, $checkpoint());
        static::assertSame(4, (int) $connection->fetchOne('SELECT count(*) FROM mapped_projection_details'));
        static::assertFalse($projectionRows->hasPendingChanges());
    }

    /** @return iterable<string, array{class-string<EventStore>, ?string, bool, 3?: bool}> */
    public static function postgresConnectionConfigurations(): iterable
    {
        yield 'shared connection via alias' => [PostgresEventStoreQueryStreams::class, null, true];
        yield 'borrowed native session' => [PostgresEventStoreQueryStreams::class, null, true, true];
        yield 'borrowed native session on a separate connection' => [
            PostgresEventStoreQueryStreams::class,
            MappedTableAdapter::class,
            true,
            true,
        ];
        yield 'QueryStreams store on a separate connection' => [
            PostgresEventStoreQueryStreams::class,
            EventStore::class,
            true,
        ];
        yield 'HStore store on a separate connection' => [PostgresEventStoreHStore::class, EventStore::class, true];
        yield 'mapped tables on a separate connection' => [
            PostgresEventStoreQueryStreams::class,
            MappedTableAdapter::class,
            true,
        ];
        yield 'transaction manager on a separate connection' => [
            PostgresEventStoreQueryStreams::class,
            TransactionManager::class,
            true,
        ];
        yield 'autowired connection service is not shared' => [PostgresEventStoreQueryStreams::class, null, false];
    }

    /** @param class-string<EventStore> $eventStore */
    #[DataProvider('postgresConnectionConfigurations')]
    public function test_standard_postgres_persistence_uses_one_connection_service(
        string $eventStore,
        ?string $separate,
        bool $shared,
        bool $borrowed = false,
    ): void {
        $container = new ContainerBuilder();
        new ProjectionExtension()->build($container);
        new SchemaExtension()->build($container);
        new MappedTableExtension()->build($container);
        new UnitOfWorkExtension()->build($container);
        $container->register(UltraNormalizer::class);
        $container->register('test.projection_connection', Connection::class)->setSynthetic(true)->setPublic(true);
        $container->register('test.different_connection', Connection::class)->setSynthetic(true)->setPublic(true);
        $container->getDefinition('test.projection_connection')->setShared($shared);
        $container->setAlias(Connection::class, 'test.projection_connection');
        $container->setAlias('test.shared_connection_alias', 'test.projection_connection');
        foreach ([
            TransactionManager::class => DbalTransactionManager::class,
            EventStore::class => $eventStore,
            ProjectionImplementationInterface::class => PostgresProjectionImplementation::class,
            SqlConnection::class => DoctrineConnection::class,
            MappedTableAdapter::class => PostgresMappedTableAdapter::class,
        ] as $id => $class) {
            $definition = $container->register($id, $class)->setAutowired(true);
            if ($borrowed && SqlConnection::class === $id) {
                $definition
                    ->setClass(NativeConnection::class)
                    ->setFactory([new Reference(Pipeline::class), 'connection']);
                $definition = $container->register(Pipeline::class)->setAutowired(true);
            }
            if (EventStore::class === $id) {
                $owner = $separate === $id ? 'test.different_connection' : 'test.shared_connection_alias';
                $container
                    ->register('test.event_sql', DoctrineConnection::class)
                    ->setArguments([new Reference($owner)]);
                $definition->setArgument('$connection', new Reference('test.event_sql'));
            } elseif ($id === (MappedTableAdapter::class === $separate ? SqlConnection::class : $separate)) {
                $definition->setArgument('$connection', new Reference('test.different_connection'));
            }
        }
        $container->getDefinition(EventStore::class)->setPublic(true);
        $container->register(ProjectionTablesSchema::class)->setAutoconfigured(true);
        $container->register(CompiledMappedProjection::class)->setAutoconfigured(true);

        if (null !== $separate || !$shared) {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage(
                $shared ? 'requires the same connection' : 'needs a shared connection service',
            );
        }
        $container->compile();
        static::assertTrue($container->isCompiled());
    }
}

#[Projection(name: 'compiled_mapped_projection', partitionBy: 'courseId')]
readonly class CompiledMappedProjection
{
    public function __construct(
        private ProjectionCourseRows $courses,
        #[Autowire(service: ProjectionTablesSchema::COURSES)]
        private MappedRowSet $courseHistory,
        #[Autowire(service: ProjectionTablesSchema::DETAILS)]
        private MappedRowSet $details,
        private Connection $connection,
        #[DefineQueryGuard('compiled_projection_courses', [new QueryGuardDependency(
            ProjectionTablesSchema::COURSES,
            'id',
        )])]
        private QueryGuard $guard,
    ) {}

    #[ProjectionHandler]
    public function created(RunnerCourseCreated $event): void
    {
        if ('history' === $event->name) {
            $this->courseHistory
                ->withKey($event->courseId)
                ->expectColumnValue('name', 'first')
                ->setColumn('name', 'history');
            return;
        }

        $this->guard->observe(
            $event->courseId,
            fn(): int => (int) $this->connection->fetchOne('SELECT count(*) FROM mapped_projection_courses WHERE id = ?', [
                $event->courseId,
            ]),
        );
        $this->details->withKey(['course_id' => $event->courseId, 'id' => 'detail'])->insert();
        $this->courses->rows->withKey($event->courseId)->insert()->setColumn('name', $event->name);
    }
}

#[Projection(name: 'compiled_mapped_projection', partitionBy: 'courseId', synchronous: true)]
final readonly class SynchronousCompiledMappedProjection extends CompiledMappedProjection {}

final readonly class ProjectionCourseRows
{
    public function __construct(
        #[Autowire(service: ProjectionTablesSchema::COURSES)]
        public MappedRowSet $rows,
    ) {}
}

final class ProjectionTablesSchema
{
    public const string COURSES = 'mapped_projection_courses';
    public const string DETAILS = 'mapped_projection_details';
    public const string APPLICATION = 'mapped_projection_application';

    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                self::COURSES,
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('name', type: ColumnType::Text),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::DETAILS,
                columns: [
                    new ColumnDefinition('course_id', type: ColumnType::Text),
                    new ColumnDefinition('id', type: ColumnType::Text),
                ],
                primaryKey: ['course_id', 'id'],
                attributes: [new RowMapping(owner: 'owner')],
                foreignKeys: ['owner' => new ForeignKeyDefinition(self::COURSES, ['course_id' => 'id'])],
            ),
            new TableDefinition(
                self::APPLICATION,
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                ],
                primaryKey: ['id'],
            ),
        ]);
    }
}

final class ApplicationMappedProjectionRows
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(ProjectionTablesSchema::APPLICATION, attributes: [new RowMapping()])]);
    }
}
