<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\Exception\PendingQueryChangesException;
use Ultra\MappedTable\GuardLockMode;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\QueryGuardDefinition;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\MappedTable\Tests\Support\RecordingGuardMappedTableAdapter;
use Ultra\MappedTable\Tests\Support\RowSetFixture;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class QueryGuardTest extends RowSetTestCase
{
    public function test_a_query_guard_requires_an_optimistic_table(): void
    {
        $fixture = $this->fixture(batched: true);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Query guards require an OptimisticRowMapping');
        new MappedTableUnitOfWork(['products' => $fixture->rows], $fixture->adapter, queryGuards: [
            new QueryGuardDefinition('usage', [new QueryGuardDependency('products', 'id')]),
        ]);
    }

    public static function tenantColumns(): iterable
    {
        yield 'scoped key' => [true, 'AAAAAAAA-0000-0000-0000-000000000001'];
        yield 'writable column' => [false, 'aaaaaaaa-0000-0000-0000-000000000001'];
    }

    #[DataProvider('tenantColumns')]
    public function test_guard_rejects_pending_writes_for_equivalent_uuid_spellings(bool $scoped, string $reader): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $table = new TableDefinition(
            'products',
            columns: [
                new ColumnDefinition('id', type: ColumnType::Text),
                new ColumnDefinition('tenant', type: ColumnType::Uuid),
            ],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping(scope: $scoped ? ['tenant'] : [])],
        );
        $rows = $adapter->compileRowSet($table)();
        $unit = new MappedTableUnitOfWork(['products' => $rows], $adapter, queryGuards: [
            new QueryGuardDefinition('usage', [new QueryGuardDependency('products', 'tenant')]),
        ]);

        $tenant = 'AAAAAAAA-0000-0000-0000-000000000001';
        if ($scoped) {
            $rows->withKey('product', ['tenant' => $tenant])->insert();
        } else {
            $rows->withKey('product')->insert()->setColumn('tenant', $tenant);
        }

        $this->expectException(PendingQueryChangesException::class);
        $unit->queryGuard('usage')->observe($reader, static fn(): never => static::fail('Query must not run.'));
    }

    public function test_assignments_request_guards_for_watched_columns_and_both_values_of_a_move(): void
    {
        $storage = new InMemoryRowDatabase();
        $trace = new \ArrayObject();
        $adapter = new RecordingGuardMappedTableAdapter($storage, static function (
            string $namespace,
            string $key,
            GuardLockMode $mode,
        ) use ($trace): void {
            $trace[] = [$namespace, $key, $mode];
        });
        $fixture = $this->fixture(storage: $storage, adapter: $adapter, columnTypes: [
            'units' => new ColumnDefinition('units', type: ColumnType::Int32),
        ]);
        $rows = $fixture->rows;
        $unit = new MappedTableUnitOfWork(['stock' => $rows], $adapter, queryGuards: [
            new QueryGuardDefinition('by_item', [new QueryGuardDependency('stock', 'id', ['units'])]),
            new QueryGuardDefinition('by_units', [new QueryGuardDependency('stock', 'units', [])]),
        ]);
        $fixture->seed(['id' => 'item', 'units' => 10, 'status' => 'open']);
        $row = $rows->withKey('item');
        static::assertSame(['units' => 10], $row->observe(['units']));
        $row->setColumn('units', 7);
        static::assertSame(['units' => 7], $row->observe(['units']));

        try {
            $unit->queryGuard('by_units')->observe(7, static fn(): never => static::fail('Query must not run.'));
            static::fail('The pending assignment affects the observed guard value.');
        } catch (PendingQueryChangesException $exception) {
            static::assertSame(7, $exception->guardValue);
        }
        $fixture->flush($unit);

        static::assertSame(
            [
                ['ultra:query_guard:by_item',  'item', GuardLockMode::EXCLUSIVE],
                ['ultra:query_guard:by_units', '10',   GuardLockMode::EXCLUSIVE],
                ['ultra:query_guard:by_units', '7',    GuardLockMode::EXCLUSIVE],
            ],
            $trace->getArrayCopy(),
        );
        static::assertSame(['units' => 7], $fixture->stored('item', ['units']));
    }

    public function test_direct_writers_and_owner_cleanup_consolidate_guards_before_query_replay(): void
    {
        $storage = new InMemoryRowDatabase();
        $trace = new \ArrayObject();
        $adapter = new RecordingGuardMappedTableAdapter($storage, static function (
            string $namespace,
            string $key,
            GuardLockMode $mode,
        ) use ($trace): void {
            $trace[] = str_replace('ultra:query_guard:', '', $namespace) . ':' . $key . ':' . $mode->name;
        });
        $root = $this->fixture(storage: $storage, adapter: $adapter);
        $rows = GuardedSchema::bookings($root->adapter, $root->tableName);
        [$owned, $lines] = $this->lineCollection(sharedWith: $root);
        $unit = new MappedTableUnitOfWork(
            [GuardedSchema::BOOKINGS => $rows, GuardedSchema::LINES => $lines],
            $root->adapter,
            queryGuards: [
                new QueryGuardDefinition('z', [
                    new QueryGuardDependency(GuardedSchema::BOOKINGS, 'status', ['note']),
                    new QueryGuardDependency(GuardedSchema::LINES, 'owner', []),
                ]),
                new QueryGuardDefinition('a', [new QueryGuardDependency(GuardedSchema::BOOKINGS, 'id', [])]),
            ],
        );

        $root->seed(['id' => 'booking', 'status' => '10', 'note' => 'original']);
        $owner = new MappedKey(['owner' => '10']);
        $line = $owner->mergedWith(new MappedKey(['id' => 'item']));
        $owned->seed([...$line->values, 'note' => 'line']);
        $unit->queryGuard('z')->observe(10, static function () use ($root, $owned, $line, $trace): array {
            $trace[] = 'query';

            return [$root->stored('booking', ['status']), $owned->stored($line, ['note'])];
        });
        $unit->queryGuard('a')->lock('20');
        $unit->queryGuard('a')->lock('3');
        $unit->lockRow('write', new MappedKey(['id' => '2']));
        $unit->lockRow('read', new MappedKey(['id' => '2']));
        $unit->lockRow('read', new MappedKey(['id' => '1']));
        $unit->lockRow('read', new MappedKey(['id' => '1']));
        $rows->withKey('booking')->expectColumnValue('status', '10')->setColumn('status', '20');
        $lines->reconcileForOwner($owner, []);

        static::assertSame(['query'], $trace->getArrayCopy());
        $root->flush($unit);
        static::assertSame(
            [
                'query',
                'a:20:SHARED',
                'a:3:SHARED',
                'z:10:EXCLUSIVE',
                'z:20:EXCLUSIVE',
                'read:manual:{"id":"1"}:EXCLUSIVE',
                'read:manual:{"id":"2"}:EXCLUSIVE',
                'write:manual:{"id":"2"}:EXCLUSIVE',
                'query',
            ],
            $trace->getArrayCopy(),
        );
        static::assertSame(['status' => '20'], $root->stored('booking', ['status']));
        static::assertFalse($owned->stored($line, ['note']));
        static::assertFalse($unit->hasPendingChanges());
        $unit->flush();
        static::assertCount(9, $trace->getArrayCopy());
    }

    public function test_postgres_acquires_mixed_guard_modes_in_one_statement_before_replay(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run the Postgres guarantee cases.');
        }
        $trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
        $connection = PostgresConnectionSupport::connection($dsn, $configuration);
        try {
            $table = 'guarded_' . bin2hex(random_bytes(4));
            $connection->executeStatement(
                "CREATE TEMP TABLE {$table} (id TEXT PRIMARY KEY, status TEXT NOT NULL, note TEXT, version_a TEXT)",
            );
            $adapter = new PostgresMappedTableAdapter($connection);
            $rows = GuardedSchema::bookings($adapter, $table);
            $unit = new MappedTableUnitOfWork([GuardedSchema::BOOKINGS => $rows], $adapter, queryGuards: [
                new QueryGuardDefinition($table, [new QueryGuardDependency(GuardedSchema::BOOKINGS, 'id', [])]),
            ]);
            $guard = $unit->queryGuard($table);
            $guard->lock('writer');
            $readKey = "reader's";
            $guard->observe($readKey, static fn(): int => (int) $connection->fetchOne('SELECT 1'));
            $manual = new MappedKey(['id' => 'manual']);
            $unit->lockRow($table, $manual);
            $rows->withKey('writer')->insert()->setColumn('status', 'new');

            $connection->beginTransaction();
            $trace->clear();
            $unit->flush();

            $entries = $trace->entries();
            $namespace = 'ultra:query_guard:' . $table;
            static::assertCount(3, $entries);
            static::assertStringContainsString('ORDER BY position', $entries[0]->sql);
            static::assertSame(
                [$namespace, $readKey, $namespace, 'writer', $table . ':manual', $manual->lockIdentifier()],
                array_values($entries[0]->parameters),
            );
            static::assertSame('SELECT 1', $entries[1]->sql);
            static::assertStringStartsWith('INSERT', $entries[2]->sql);

            $lockModeSql = <<<'SQL'
                SELECT mode FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()
                  AND classid = hashtext(?)::oid AND objid = hashtext(?)::oid AND objsubid = 2 AND granted
                SQL;
            foreach ([
                [$namespace, $readKey, 'ShareLock'],
                [$namespace, 'writer', 'ExclusiveLock'],
                [$table . ':manual', $manual->lockIdentifier(), 'ExclusiveLock'],
            ] as [$lockNamespace, $key, $mode]) {
                static::assertSame($mode, $connection->fetchOne($lockModeSql, [$lockNamespace, $key]));
            }
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
    }

    /** @return iterable<string, array{string, int|string, ?class-string<\Throwable>}> */
    public static function pendingReads(): iterable
    {
        yield 'watched update' => ['watched', '10', PendingQueryChangesException::class];
        yield 'insert' => ['insert', '10', PendingQueryChangesException::class];
        yield 'delete' => ['delete', '10', PendingQueryChangesException::class];
        yield 'blind upsert' => ['upsert', '10', \LogicException::class];
        yield 'unwatched update' => ['unwatched', '10', null];
        yield 'unchanged watched value' => ['unchanged', '10', null];
        yield 'another value' => ['watched', '30', null];
        yield 'before a move' => ['move', 10, PendingQueryChangesException::class];
        yield 'after a move' => ['move', '20', PendingQueryChangesException::class];
        yield 'unknown previous value' => ['unknown', '30', \LogicException::class];
        yield 'check only' => ['check', '10', null];
    }

    #[DataProvider('pendingReads')]
    public function test_initial_read_checks_the_pending_plan_before_calling_the_query(
        string $mutation,
        int|string $value,
        ?string $failure,
    ): void {
        [$root, $rows, $unit] = $this->bookings();
        if (!in_array($mutation, ['insert', 'upsert'], true)) {
            $root->seed(['id' => 'booking', 'status' => '10', 'note' => 'original', 'version_a' => 'one']);
        }

        $row = $rows->withKey('booking');
        if (!in_array($mutation, ['insert', 'upsert', 'unknown'], true)) {
            $row->expectColumnValue('status', '10');
        }
        match ($mutation) {
            'watched', 'unknown' => $row->setColumn('note', 'changed'),
            'insert' => $row->insert()->setColumn('status', '10'),
            'upsert' => $row->upsert()->setColumn('status', '10'),
            'delete' => $row->delete(),
            'unwatched' => $row->setColumn('version_a', 'two'),
            'unchanged' => $row->expectColumnValue('note', 'original')->setColumns([
                'note' => 'original',
                'version_a' => 'two',
            ]),
            'move' => $row->setColumn('status', '20'),
            'check' => null,
        };
        $calls = 0;
        try {
            $unit->queryGuard('booking')->observe($value, static function () use (&$calls): int {
                return ++$calls;
            });
            static::assertNull($failure);
            static::assertSame(1, $calls);
        } catch (\LogicException $exception) {
            static::assertSame($failure, $exception::class);
            if ($exception instanceof PendingQueryChangesException) {
                static::assertSame('booking', $exception->guardName);
                static::assertSame($value, $exception->guardValue);
                static::assertSame(GuardedSchema::BOOKINGS, $exception->rowSet);
                static::assertSame('booking', $exception->key->value('id'));
            }
            static::assertSame(0, $calls);
            $rows->clear();
            static::assertFalse($unit->hasPendingChanges());
        }
    }

    public function test_whole_table_reconciliation_without_a_guard_value_is_rejected(): void
    {
        [$fixture, $rows, $unit] = $this->bookings();
        $fixture->seed(['id' => 'booking', 'status' => '10']);
        $rows->reconcileRows([]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires reconciliation to fix its value column');
        try {
            $fixture->flush($unit);
        } finally {
            static::assertSame(['status' => '10'], $fixture->stored('booking', ['status']));
        }
    }

    public function test_failed_replay_leaves_writes_unapplied_and_clear_discards_the_observation(): void
    {
        [$root, $rows, $unit] = $this->bookings();
        $root->seed(['id' => 'booking', 'status' => '10', 'note' => 'original']);
        $result = 1;
        $read = static function () use (&$result): int|string {
            return $result;
        };

        static::assertSame(1, $unit->queryGuard('booking')->observe('10', $read));
        static::assertTrue($unit->hasPendingChanges());
        $rows->withKey('booking')->expectColumnValue('status', '10')->setColumn('note', 'changed');
        $result = '1';
        try {
            $root->flush($unit);
            static::fail('A replay compares PHP types strictly.');
        } catch (ConcurrencyException $exception) {
            static::assertStringContainsString('booking(10)', $exception->getMessage());
            static::assertSame(['note' => 'original'], $root->stored('booking', ['note']));
            static::assertTrue($unit->hasPendingChanges());
        }

        $unit->clear();
        static::assertFalse($unit->hasPendingChanges());
        static::assertSame('1', $unit->queryGuard('booking')->observe('10', $read));
        $root->flush($unit);
        static::assertFalse($unit->hasPendingChanges());
    }

    public function test_empty_reconciliation_with_an_unknown_guard_value_is_rejected(): void
    {
        [$fixture, $lines] = $this->lineCollection();
        $unit = new MappedTableUnitOfWork(
            [GuardedSchema::LINES => $lines],
            $fixture->adapter,
            queryGuards: [new QueryGuardDefinition('item', [new QueryGuardDependency(GuardedSchema::LINES, 'id')])],
        );
        $lines->reconcileForOwner(new MappedKey(['owner' => 'one']), []);
        $this->expectExceptionMessage('requires reconciliation to fix its value column "id" in the owner key');
        $fixture->flush($unit);
    }

    public function test_empty_reconciliation_rejects_an_initial_read_of_that_owner(): void
    {
        [$fixture, $lines] = $this->lineCollection();
        $owner = new MappedKey(['owner' => 'one']);
        $unit = new MappedTableUnitOfWork(
            [GuardedSchema::LINES => $lines],
            $fixture->adapter,
            queryGuards: [new QueryGuardDefinition('membership', [
                new QueryGuardDependency(GuardedSchema::LINES, 'owner', []),
            ])],
        );
        $lines->reconcileForOwner($owner, []);

        try {
            $unit->queryGuard('membership')->observe('one', static fn() => static::fail('The query must not execute.'));
            static::fail('The reconciliation affects the query.');
        } catch (PendingQueryChangesException $exception) {
            static::assertSame($owner, $exception->key);
            $lines->clear();
            static::assertFalse($unit->hasPendingChanges());
        }
    }

    public function test_an_invalid_query_result_does_not_register_a_reader_lock(): void
    {
        [, , $unit] = $this->bookings();
        try {
            $unit->queryGuard('booking')->observe('one', static fn(): array => [new \stdClass()]);
            static::fail('The observation must have a stable result.');
        } catch (\InvalidArgumentException) {
            static::assertFalse($unit->hasPendingChanges());
        }
    }

    public function test_flushing_a_manual_lock_requires_a_transaction_with_no_mapped_rows(): void
    {
        $storage = new InMemoryRowDatabase();
        $unitOfWork = new MappedTableUnitOfWork([], new InMemoryMappedTableAdapter($storage));
        $unitOfWork->lockRow('companies', new MappedKey(['id' => 'company']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');
        $unitOfWork->flush();
    }

    public function test_even_a_guard_only_flush_requires_a_transaction_on_the_mapped_adapter(): void
    {
        [, , $unit] = $this->bookings();
        $unit->queryGuard('booking')->lock('booking');
        $unrelatedStorage = new InMemoryRowDatabase();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('active transaction');
        $unrelatedStorage->transactional($unit->flush(...));
    }

    public function test_empty_reconciliation_waits_for_a_postgres_query_reader_of_the_same_owner(): void
    {
        [$fixture, $lines] = $this->lineCollection('postgres');
        $connection = $fixture->connection();
        $name = 'membership_' . $fixture->tableName;
        $definitions = [new QueryGuardDefinition($name, [new QueryGuardDependency(GuardedSchema::LINES, 'owner', [])])];
        $reader = new MappedTableUnitOfWork(
            [GuardedSchema::LINES => $lines],
            $fixture->adapter,
            queryGuards: $definitions,
        );
        $owner = new MappedKey(['owner' => 'one']);
        $count = static fn(): int => (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $connection->quoteSingleIdentifier($fixture->tableName) . ' WHERE owner = ?',
            ['one'],
        );
        static::assertSame(0, $reader->queryGuard($name)->observe('one', $count));
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        assert(is_string($dsn));
        $other = PostgresConnectionSupport::connection($dsn);

        try {
            $otherAdapter = new PostgresMappedTableAdapter($other);
            $otherLines = GuardedSchema::lines($otherAdapter, $fixture->tableName);
            $writer = new MappedTableUnitOfWork(
                [GuardedSchema::LINES => $otherLines],
                $otherAdapter,
                queryGuards: $definitions,
            );
            $connection->beginTransaction();
            $reader->flush();
            $otherLines->reconcileForOwner(new MappedKey(['owner' => 'two']), []);
            $other->transactional($writer->flush(...));

            $otherLines->reconcileForOwner($owner, []);
            try {
                $other->transactional(static function () use ($other, $writer): void {
                    $other->executeStatement("SET LOCAL lock_timeout = '50ms'");
                    $writer->flush();
                });
                static::fail('The empty reconciliation must take the writer lock.');
            } catch (DriverException $exception) {
                static::assertStringContainsString('lock timeout', $exception->getMessage());
                static::assertTrue($writer->hasPendingChanges());
            }

            $connection->commit();
            $other->transactional($writer->flush(...));
            static::assertFalse($writer->hasPendingChanges());

            static::assertSame(0, $reader->queryGuard($name)->observe('one', $count));
            $otherLines->withKey($owner->mergedWith(new MappedKey(['id' => 'inserted'])))->insert();
            $other->transactional($writer->flush(...));
            $this->expectException(ConcurrencyException::class);
            $fixture->flush($reader);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $other->close();
        }
    }

    /** @return array{RowSetFixture, OptimisticRowSet, MappedTableUnitOfWork} */
    private function bookings(): array
    {
        $fixture = $this->fixture();
        $rows = GuardedSchema::bookings($fixture->adapter, $fixture->tableName);
        $unit = new MappedTableUnitOfWork(
            [GuardedSchema::BOOKINGS => $rows],
            $fixture->adapter,
            queryGuards: [new QueryGuardDefinition('booking', [
                new QueryGuardDependency(GuardedSchema::BOOKINGS, 'status', ['note']),
            ])],
        );

        return [$fixture, $rows, $unit];
    }

    /** @return array{RowSetFixture, OptimisticRowSet} */
    private function lineCollection(string $backend = 'memory', ?RowSetFixture $sharedWith = null): array
    {
        $fixture = $this->fixture(
            $backend,
            ['owner', 'id'],
            storage: $sharedWith?->storage,
            adapter: $sharedWith?->adapter,
        );

        return [$fixture, GuardedSchema::lines($fixture->adapter, $fixture->tableName)];
    }
}

final class GuardedSchema
{
    public const string BOOKINGS = 'guarded_booking';
    public const string LINES = 'guarded_line';

    public static function bookings(MappedTableAdapter $adapter, string $table): OptimisticRowSet
    {
        $schema = new SchemaDefinition([
            new TableDefinition(
                self::BOOKINGS,
                $table,
                [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                    new ColumnDefinition('version_a', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new OptimisticRowMapping()],
            ),
        ]);

        return $adapter->compileRowSet($schema->table(self::BOOKINGS))();
    }

    public static function lines(MappedTableAdapter $adapter, string $table): OptimisticRowSet
    {
        $schema = new SchemaDefinition([
            new TableDefinition(
                self::LINES,
                $table,
                [
                    new ColumnDefinition('owner', type: ColumnType::Text),
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('note', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['owner', 'id'],
                attributes: [new OptimisticRowMapping(ownerColumns: ['owner'])],
            ),
        ]);

        return $adapter->compileRowSet($schema->table(self::LINES))();
    }
}
