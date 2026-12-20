<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\MappedTable\Attribute\DefineQueryGuard;
use Ultra\MappedTable\Guard\QueryGuardRules;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDefinition;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\MappedTable\RowMapping;
use Ultra\MappedTable\Storage\PostgresRowSetSql;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SqlType;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class DefinedRowSetsTest extends RowSetTestCase
{
    /** @return iterable<string, array{string, bool, bool}> */
    public static function configuredAdapters(): iterable
    {
        yield 'memory adapter resolved at runtime' => ['memory', true, true];
        yield 'Postgres adapter resolved at runtime' => ['postgres', true, false];
        yield 'Postgres adapter configured as a service' => ['postgres', false, false];
        yield 'single-writer Postgres adapter' => ['postgres', true, true];
    }

    #[DataProvider('configuredAdapters')]
    public function test_definitions_compile_to_shared_row_sets_using_the_application_adapter(
        string $backend,
        bool $syntheticAdapter,
        bool $singleWriter,
    ): void {
        $fixture = $this->fixture($backend);
        $storage = $fixture->storage;
        if ($storage instanceof InMemoryRowDatabase) {
            $adapter = new InMemoryMappedTableAdapter($storage);
        } else {
            $storage->executeStatement('CREATE TEMP TABLE mapped_definition_orders (id TEXT PRIMARY KEY)');
            $storage->executeStatement(
                'CREATE TEMP TABLE mapped_definition_lines (owner TEXT REFERENCES mapped_definition_orders (id), id TEXT, tags TEXT[], aliases TEXT[], PRIMARY KEY (owner, id))',
            );
            $adapter = new PostgresMappedTableAdapter($storage);
        }
        CompileTimeRowsSchema::$definitions = 0;

        try {
            $container = self::container(
                $singleWriter ? SingleWriterCompileTimeLines::class : CompileTimeLines::class,
                [
                    new QueryGuardDefinition('lines', [
                        new QueryGuardDependency(CompileTimeRowsSchema::LINES, 'owner', ['tags']),
                        new QueryGuardDependency(CompileTimeRowsSchema::LINES, 'owner', ['aliases']),
                    ]),
                ],
            );
            new UnitOfWorkExtension()->build($container);
            if ($syntheticAdapter) {
                $container->register(MappedTableAdapter::class, $adapter::class)->setSynthetic(true)->setPublic(true);
            } else {
                $container->register(Connection::class)->setSynthetic(true)->setPublic(true);
                $container->setParameter('test.adapter_class', PostgresMappedTableAdapter::class);
                $container
                    ->register(MappedTableAdapter::class, '%test.adapter_class%')
                    ->setArguments([new Reference(Connection::class)]);
            }
            $container->register(DirectLineWriter::class)->setAutowired(true)->setPublic(true);
            $container->setAlias('test.lines', CompileTimeRowsSchema::LINES)->setPublic(true);
            $container->setAlias('test.orders', CompileTimeRowsSchema::ORDERS)->setPublic(true);
            $container->setAlias('test.unit_of_work', UnitOfWork::class)->setPublic(true);
            $container->setAlias('test.coordination', MappedTableUnitOfWork::class)->setPublic(true);
            $container->compile();
            if ('postgres' === $backend) {
                $lineService = $container->findDefinition('test.lines');
                static::assertSame('createCompiled', $lineService->getFactory()[1]);
                $sql = $lineService->getArgument(1);
                static::assertInstanceOf(Definition::class, $sql);
                static::assertSame(PostgresRowSetSql::class, $sql->getClass());
                static::assertSame(' WHERE "owner" = ?', $sql->getArgument(7));
                static::assertSame('"aliases" = ?', $sql->getArgument(1)['aliases']['assign']);
                static::assertSame(2, count($lineService->getArguments()));
            }
            $coordination = $container->findDefinition('test.coordination');
            static::assertSame(MappedTableAdapter::class, (string) $coordination->getArgument(1));
            static::assertSame(
                [
                    'mapped_definition_orders' => [
                        'id' => CompileTimeRowsSchema::ORDERS,
                        'position' => 0,
                        'referenced' => true,
                    ],
                    'mapped_definition_lines' => [
                        'id' => CompileTimeRowsSchema::LINES,
                        'position' => 1,
                        'referenced' => false,
                    ],
                ],
                $coordination->getArgument(2),
            );
            $guardRules = $coordination->getArgument(3);
            static::assertInstanceOf(Definition::class, $guardRules);
            static::assertSame(QueryGuardRules::class, $guardRules->getClass());
            static::assertSame(['lines' => [CompileTimeRowsSchema::LINES => [0]]], $guardRules->getArgument(1));
            static::assertSame([CompileTimeRowsSchema::LINES => [0]], $guardRules->getArgument(2));
            static::assertSame(
                ['owner' => true, 'tags' => true, 'aliases' => true],
                $guardRules->getArgument(0)[0]->getArgument(4),
            );

            $dumpedClass = 'MappedTableContainer' . bin2hex(random_bytes(8));
            $file = tempnam(sys_get_temp_dir(), 'mapped-table-');
            assert(is_string($file));
            try {
                file_put_contents($file, new PhpDumper($container)->dump(['class' => $dumpedClass]));
                require $file;
            } finally {
                unlink($file);
            }

            $compiled = new $dumpedClass();
            if ($syntheticAdapter) {
                $compiled->set(MappedTableAdapter::class, $adapter);
            } else {
                $compiled->set(Connection::class, $storage);
            }
            $lines = $compiled->get('test.lines');
            static::assertFalse($compiled->initialized('test.orders'));
            $columns = $lines->mappingForCoordination()->columns;
            static::assertSame($columns['tags'], $columns['aliases']);
            static::assertSame(
                $columns['owner'],
                $compiled->get('test.orders')->mappingForCoordination()->column('id'),
            );
            $writer = $compiled->get(DirectLineWriter::class);
            static::assertSame($lines, $writer->lines);
            $queries = 0;
            $writer->guard->observe('one', static function () use (&$queries): int {
                ++$queries;

                return 0;
            });
            $line = new MappedKey(['owner' => 'one', 'id' => 'line']);
            $writer
                ->lines
                ->withKey($line)
                ->insert()
                ->setColumns(['tags' => ['one', 'two'], 'aliases' => ['third']]);
            $compiled->get('test.orders')->withKey('one')->insert();
            static::assertSame(
                ['tags' => ['one', 'two'], 'aliases' => ['third']],
                $lines->rowsForOwner(new MappedKey(['owner' => 'one']))[0]->columns,
            );
            $unitOfWork = $compiled->get('test.unit_of_work');
            static::assertTrue($unitOfWork->hasPendingChanges());
            $fixture->flush($unitOfWork);
            static::assertSame(2, $queries);
            static::assertFalse($unitOfWork->hasPendingChanges());
            static::assertSame(
                ['tags' => ['one', 'two'], 'aliases' => ['third']],
                $lines->withKey($line)->get(['tags', 'aliases']),
            );
            $lines->withKey($line)->expectColumnValue('tags', ['one', 'two'])->setColumn('tags', ['updated']);
            $fixture->flush($unitOfWork);
            static::assertSame(['tags' => ['updated']], $lines->withKey($line)->get(['tags']));
            $owner = new MappedKey(['owner' => 'one']);
            $lines->expectSameRowKeysForOwner($owner, [$line]);
            $lines->reconcileForOwner($owner, []);
            $fixture->flush($unitOfWork);
            static::assertSame([], $lines->rowsForOwner($owner));

            $lines->withKey(['owner' => 'one', 'id' => 'b'])->insert();
            $lines->withKey(['owner' => 'one', 'id' => 'a'])->insert();
            static::assertSame(
                'postgres' === $backend && $singleWriter ? ['b', 'a'] : ['a', 'b'],
                array_map(
                    static fn(MappedKey $key) => $key->value('id'),
                    array_column($lines->updatePlan()->rowUpdates, 'key'),
                ),
            );
            $fixture->flush($unitOfWork);
            static::assertSame('a', $lines->rowsForOwner($owner)[0]->key->value('id'));
            static::assertSame(1, CompileTimeRowsSchema::$definitions);
        } finally {
            if (!$storage instanceof InMemoryRowDatabase) {
                $storage->executeStatement(
                    'DROP TABLE pg_temp.mapped_definition_lines, pg_temp.mapped_definition_orders',
                );
            }
        }
    }

    public function test_compilation_requires_a_shared_adapter(): void
    {
        $container = self::container();
        $container->register(MappedTableAdapter::class, InMemoryMappedTableAdapter::class)->setShared(false);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('require a shared MappedTableAdapter');
        $container->compile();
    }

    public function test_compilation_rejects_a_service_that_cannot_bind_mapped_row_sets(): void
    {
        $container = self::container();
        $container->register(MappedTableAdapter::class, InMemoryRowDatabase::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must extend MappedTableAdapter');
        $container->compile();
    }

    public function test_attribute_declares_a_guard_in_a_mapped_table_only_container(): void
    {
        $container = self::container();
        $container->register(InMemoryRowDatabase::class, InMemoryRowDatabase::class);
        $container
            ->register(MappedTableAdapter::class, InMemoryMappedTableAdapter::class)
            ->setArguments([new Reference(InMemoryRowDatabase::class)]);
        $container
            ->register(AttributeGuardReader::class, AttributeGuardReader::class)
            ->setAutowired(true)
            ->setPublic(true);
        $container->getDefinition(InMemoryRowDatabase::class)->setPublic(true);
        $container->compile();

        $reader = $container->get(AttributeGuardReader::class);
        static::assertInstanceOf(AttributeGuardReader::class, $reader);
        static::assertSame('empty', $reader->observe('one'));
        $storage = $container->get(InMemoryRowDatabase::class);
        static::assertInstanceOf(InMemoryRowDatabase::class, $storage);
        $storage->seedRow('mapped_definition_orders', 'id', ['id' => 'one']);

        $this->expectException(\Ultra\UnitOfWork\Exception\ConcurrencyException::class);
        $storage->transactional($reader->flush(...));
    }

    /** @return iterable<string, array{0: list<QueryGuardDefinition>, 1: string, 2?: bool}> */
    public static function invalidQueryGuards(): iterable
    {
        yield 'empty dependencies' => [[new QueryGuardDefinition('guard', [])], 'at least one dependency'];
        yield 'missing dependency' => [
            [new QueryGuardDefinition('guard', [
                new QueryGuardDependency(CompileTimeRowsSchema::LINES, 'owner'),
            ])],
            'watches unknown row set definition',
        ];
        yield 'unknown watched column' => [
            [new QueryGuardDefinition('guard', [
                new QueryGuardDependency(CompileTimeRowsSchema::ORDERS, 'id', ['unknown']),
            ])],
            'Unknown column "unknown"',
        ];
        yield 'ambiguous guard name' => [
            [
                new QueryGuardDefinition('guard', [new QueryGuardDependency(CompileTimeRowsSchema::ORDERS, 'id')]),
                new QueryGuardDefinition('guard', [new QueryGuardDependency(CompileTimeRowsSchema::ORDERS, 'id')]),
            ],
            'unique, non-empty name',
        ];
        yield 'invalid value column' => [
            [new QueryGuardDefinition('guard', [
                new QueryGuardDependency(CompileTimeRowsSchema::LINES, 'tags'),
            ])],
            'needs a non-null int or string value column',
            true,
        ];
    }

    #[DataProvider('invalidQueryGuards')]
    public function test_invalid_query_guards_fail_during_container_compilation(
        array $guards,
        string $message,
        bool $registerLines = false,
    ): void {
        $container = self::container($registerLines ? CompileTimeLines::class : null, $guards);

        $container->register(MappedTableAdapter::class, InMemoryMappedTableAdapter::class)->setSynthetic(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $container->compile();
    }

    public function test_compilation_requires_the_concrete_backend_of_a_synthetic_adapter(): void
    {
        $container = self::container();
        $container->register(MappedTableAdapter::class, MappedTableAdapter::class)->setSynthetic(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must declare its concrete class');
        $container->compile();
    }

    public function test_defined_rows_require_the_declared_representations_and_immutable_keys(): void
    {
        [, $rows] = $this->ownedRows('memory');
        $key = new MappedKey(['tenant' => 'one', 'owner' => 'order', 'id' => 'line']);
        $invalid = [
            static fn() => $rows->withKey(new MappedKey(['tenant' => 'one', 'owner' => 1, 'id' => 'line']))->get(),
            static fn() => $rows->rowsForOwner(new MappedKey(['owner' => 'order'])),
            static fn() => $rows->withKey($key)->setColumn('status', 3),
            static fn() => $rows->withKey($key)->setColumn('owner', 'moved'),
            static fn() => $rows->withKey($key)->expectColumnValue('unknown', 'value'),
            static fn() => $rows->withKey($key)->get(['unknown']),
        ];
        foreach ($invalid as $operation) {
            try {
                $operation();
                static::fail('Invalid input must be rejected by the mapped row set.');
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }

        $rows->withKey($key)->insert()->setColumn('status', null);
        static::assertSame(['status' => null], $rows->withKey($key)->get(['status']));
    }

    #[DataProvider('backends')]
    public function test_owner_collection_uses_the_mapped_key_for_reads_writes_and_reconciliation(string $backend): void
    {
        $columns = [
            'user_id' => new ColumnDefinition('user_id', type: 'text'),
            'workspace_id' => new ColumnDefinition('workspace_id', type: 'text'),
        ];
        $fixture = $this->fixture($backend, columnTypes: $columns);
        if ('postgres' === $backend) {
            $connection = $fixture->connection();
            $connection->executeStatement(sprintf(
                'ALTER TABLE %s ALTER COLUMN id SET DEFAULT gen_random_uuid()::text, ADD UNIQUE (user_id, workspace_id)',
                $connection->quoteSingleIdentifier($fixture->tableName),
            ));
        }
        $rows = $fixture->adapter->compileRowSet(
            new TableDefinition(
                $fixture->tableName,
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    ...array_values($columns),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(ownerColumns: ['user_id'], key: ['user_id', 'workspace_id'])],
            ),
        )();
        $owner = ['user_id' => 'user'];
        $key = $owner + ['workspace_id' => 'first'];
        $fixture->seed(['id' => 'original', ...$key, 'status' => 'pending']);
        $rows->withKey($key)->upsert()->setColumn('status', 'active');
        $fixture->flush($rows);
        static::assertSame(['status' => 'active'], $fixture->stored('original', ['status']));
        static::assertSame(['id' => 'original'], $rows->withKey($key)->get(['id']));

        $second = $owner + ['workspace_id' => 'second'];
        $rows->withKey($second)->insert()->setColumn('id', 'other');
        $fixture->flush($rows);
        static::assertCount(2, $rows->rowsForOwner($owner));
        $rows->reconcileForOwner($owner, [new MappedRow(new MappedKey($key), ['status' => 'retained'])]);
        $fixture->flush($rows);
        static::assertFalse($fixture->stored('other'));
        static::assertSame(['status' => 'retained'], $fixture->stored('original', ['status']));
        static::assertSame([$key], $rows->getMany([$key], []));
    }

    #[DataProvider('backends')]
    public function test_read_projections_can_select_keys_only_or_nullable_values(string $backend): void
    {
        $fixture = $this->fixture($backend, ['id', 'owner']);
        $owner = ['owner' => 'order'];
        $key = new MappedKey([...$owner, 'id' => 'line']);
        $fixture->seed([...$key->values, 'status' => 'outside the projection']);
        $table = $fixture->tableName;
        $schema = new SchemaDefinition([
            new TableDefinition(
                $table,
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('owner', type: ColumnType::Text),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('status', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['id', 'owner'],
                attributes: [new RowMapping(ownerColumns: ['owner'])],
            ),
        ]);
        $rows = $fixture->adapter->compileRowSet($schema->table($table))();
        static::assertSame([], $rows->rowsForOwner($owner, [])[0]->columns);
        static::assertSame($key->values, $rows->withKey($key)->get([]));
        static::assertSame(['note' => null], $rows->rowsForOwner($owner, ['note'])[0]->columns);
        $rows->withKey($key)->expectColumnValue('note', null);
        $fixture->flush($rows);
        static::assertFalse($rows->hasPendingChanges());
    }

    public function test_defined_collections_cannot_reconcile_the_entire_table(): void
    {
        [, $rows] = $this->ownedRows('memory');
        $this->expectException(\LogicException::class);
        $rows->reconcileRows([]);
    }

    public function test_key_columns_must_be_known_and_non_nullable(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TableDefinition(
            'line',
            columns: [new ColumnDefinition('id', type: ColumnType::Text, nullable: true)],
            primaryKey: ['id'],
        );
    }

    /** @param class-string|null $lines @param list<QueryGuardDefinition> $guards */
    private static function container(?string $lines = null, array $guards = []): ContainerBuilder
    {
        $container = new ContainerBuilder();
        new SchemaExtension()->build($container);
        new MappedTableExtension(queryGuards: $guards)->build($container);
        $container->register(CompileTimeRowsSchema::class)->setAutoconfigured(true);
        if (null !== $lines) {
            $container->register($lines)->setAutoconfigured(true);
        }

        return $container;
    }
}

final class CompileTimeRowsSchema
{
    public const string ORDERS = 'mapped_definition_orders';
    public const string LINES = 'mapped_definition_lines';

    public static int $definitions = 0;

    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        ++self::$definitions;

        return new SchemaDefinition([
            new TableDefinition(
                self::ORDERS,
                columns: [new ColumnDefinition('id', type: ColumnType::Text)],
                primaryKey: ['id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::LINES,
                columns: [
                    new ColumnDefinition('owner', type: ColumnType::Text),
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('tags', type: SqlType::fromSql('text[]'), nullable: true),
                    new ColumnDefinition('aliases', type: SqlType::fromSql('text[]'), nullable: true),
                ],
                primaryKey: ['owner', 'id'],
                foreignKeys: ['owner' => new ForeignKeyDefinition(self::ORDERS, ['owner' => 'id'])],
            ),
        ]);
    }
}

final readonly class DirectLineWriter
{
    public function __construct(
        #[Autowire(service: CompileTimeRowsSchema::LINES)]
        public MappedRowSet $lines,
        #[Autowire(service: QueryGuard::class . '.lines')]
        public QueryGuard $guard,
    ) {}
}

final readonly class AttributeGuardReader
{
    public function __construct(
        #[DefineQueryGuard('orders', [new QueryGuardDependency(CompileTimeRowsSchema::ORDERS, 'id')])]
        private QueryGuard $guard,
        private InMemoryRowDatabase $storage,
        private MappedTableUnitOfWork $unitOfWork,
    ) {}

    public function observe(string $id): string
    {
        return $this->guard->observe($id, fn(): string => false === $this->storage->row(
            'mapped_definition_orders',
            'id',
            $id,
        )
                ? 'empty'
                : 'present');
    }

    public function flush(): void
    {
        $this->unitOfWork->flush();
    }
}

final class CompileTimeLines
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(CompileTimeRowsSchema::LINES, attributes: [new RowMapping(
            owner: 'owner',
        )])]);
    }
}

final class SingleWriterCompileTimeLines
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(CompileTimeRowsSchema::LINES, attributes: [new RowMapping(
            owner: 'owner',
            singleWriter: true,
        )])]);
    }
}
