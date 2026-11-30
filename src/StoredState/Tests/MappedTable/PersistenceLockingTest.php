<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Ultra\MappedTable\Codec\IntegerCodec;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetDefinition;
use Ultra\MappedTable\MappedTablePolicy;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Testing\Concurrent\Cluster;
use Ultra\Testing\Concurrent\Worker;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class PersistenceLockingTest extends RowSetTestCase
{
    public function test_competing_postgres_upserts_add_their_deltas_to_the_row_created_by_another_writer(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: [
            'units' => new ColumnDefinition('units', type: ColumnType::Int64),
        ]);
        $connection = $fixture->connection();
        $other = PostgresConnectionSupport::connection((string) getenv('ULTRA_TEST_POSTGRES_DSN'));
        $adapter = new PostgresMappedTableAdapter($other);
        $competing = $fixture->newRows($adapter);
        $writer = new MappedTableUnitOfWork([$fixture->tableName => $competing], $adapter);
        $fixture->rows->withKey('row')->upsert()->incrementColumn('units', 10);
        $competing->withKey('row')->upsert()->incrementColumn('units', -3);
        $connection->beginTransaction();
        try {
            $fixture->unit()->flush();
            $other->beginTransaction();
            $other->executeStatement("SET LOCAL lock_timeout = '10ms'");
            try {
                $writer->flush();
                static::fail('The competing upsert must wait for the insertion.');
            } catch (DriverException $exception) {
                static::assertSame('55P03', $exception->getSQLState());
            } finally {
                $other->rollBack();
            }
            $connection->commit();
            $other->transactional($writer->flush(...));

            static::assertSame(['units' => 7], $fixture->stored('row', ['units']));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $other->close();
        }
    }

    public function test_two_transactions_can_flush_an_absence_check_for_the_same_key(): void
    {
        $fixture = $this->fixture('postgres', allowAbsentObservations: true);
        $connection = $fixture->connection();
        $other = PostgresConnectionSupport::connection((string) getenv('ULTRA_TEST_POSTGRES_DSN'));
        $adapter = new PostgresMappedTableAdapter($other, tablePolicies: [
            $fixture->tableName => new MappedTablePolicy(allowAbsentObservations: true),
        ]);
        $rows = $fixture->newRows($adapter);
        $reader = new MappedTableUnitOfWork([$fixture->tableName => $rows], $adapter);
        $fixture->rows->withKey('missing')->expectAbsent();
        $fixture->rows->withKey('created')->insert();
        $rows->withKey('missing')->expectAbsent();

        $connection->beginTransaction();
        try {
            $fixture->unit()->flush();
            $other->transactional(static function () use ($other, $reader): void {
                $other->executeStatement("SET LOCAL lock_timeout = '10ms'");
                $reader->flush();
            });
            static::assertFalse($reader->hasPendingChanges());
            static::assertTrue($connection->isTransactionActive());
        } finally {
            $connection->rollBack();
            $other->close();
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function competingWrites(): iterable
    {
        yield 'checked row versus update' => ['present', 'update', true];
        yield 'checked row without absence protection versus update' => ['present', 'update', false];
        yield 'absent row versus insert' => ['absent', 'insert', true];
        yield 'absent row versus upsert' => ['absent', 'upsert', true];
    }

    #[DataProvider('competingWrites')]
    public function test_a_flushed_observation_blocks_competing_writes_until_its_transaction_ends(
        string $expectation,
        string $operation,
        bool $allowAbsentObservations,
    ): void {
        $fixture = $this->fixture('postgres', allowAbsentObservations: $allowAbsentObservations);
        $connection = $fixture->connection();
        if ('present' === $expectation) {
            $fixture->seed(['id' => 'row', 'status' => 'pending']);
            $fixture->rows->withKey('row')->expectColumnValue('status', 'pending');
        } else {
            $fixture->rows->withKey('row')->expectAbsent();
        }
        $other = PostgresConnectionSupport::connection((string) getenv('ULTRA_TEST_POSTGRES_DSN'));
        $adapter = new PostgresMappedTableAdapter($other, tablePolicies: [
            $fixture->tableName => new MappedTablePolicy($allowAbsentObservations),
        ]);
        $competing = $fixture->newRows($adapter);
        $writer = new MappedTableUnitOfWork([$fixture->tableName => $competing], $adapter);
        if ('update' === $operation) {
            $competing->withKey('row')->setColumn('status', 'paid');
        } else {
            $competing->withKey('row')->{$operation}()->setColumn('status', 'paid');
        }
        $connection->beginTransaction();
        try {
            $fixture->unit()->flush();
            $other->beginTransaction();
            $other->executeStatement("SET LOCAL lock_timeout = '10ms'");
            try {
                $writer->flush();
                static::fail('The competing write must wait for the observation transaction.');
            } catch (DriverException $exception) {
                static::assertStringContainsString('lock timeout', $exception->getMessage());
            } finally {
                $other->rollBack();
            }
            $connection->commit();
            $other->transactional($writer->flush(...));
            static::assertSame(['status' => 'paid'], $fixture->stored('row', ['status']));
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    /** @return iterable<string, array{bool, string}> */
    public static function absenceProtectionPolicies(): iterable
    {
        foreach ([true, false] as $protected) {
            foreach (['insert', 'upsert'] as $operation) {
                yield ($protected ? 'protected' : 'unprotected') . ' ' . $operation => [$protected, $operation];
            }
        }
    }

    #[DataProvider('absenceProtectionPolicies')]
    public function test_table_policy_controls_creation_locks(bool $protected, string $operation): void
    {
        $fixture = $this->fixture('postgres', ['tenant', 'id'], allowAbsentObservations: $protected);
        $connection = $fixture->connection();
        foreach (['first', 'second'] as $id) {
            $row = $fixture->rows->withKey(new MappedKey(['tenant' => 'tenant-1', 'id' => $id]));
            if ('insert' === $operation) {
                $row->expectAbsent();
            }
            $row->{$operation}()->setColumn('status', 'new');
        }

        $connection->beginTransaction();
        try {
            $fixture->unit()->flush();
            static::assertSame(2, (int) $connection->fetchOne('SELECT count(*) FROM ' . $fixture->tableName));
            static::assertSame(
                $protected ? 2 : 0,
                (int) $connection->fetchOne(
                    "SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'",
                ),
            );
        } finally {
            $connection->rollBack();
        }
    }

    public function test_disabled_absence_protection_preserves_row_set_expectations(): void
    {
        $fixture = $this->fixture('postgres');
        $fixture->rows->expectSameRowKeys([]);
        $fixture->connection()->beginTransaction();
        try {
            $fixture->unit()->flush();
            static::assertSame(
                1,
                (int) $fixture
                    ->connection()
                    ->fetchOne("SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'"),
            );
        } finally {
            $fixture->connection()->rollBack();
        }
        $fixture->rows->clear();
        $fixture->rows->expectSameRowKeys([]);
        $fixture->seed(['id' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[Group('slow')]
    public function test_owner_membership_reads_inserts_committed_while_waiting_for_its_lock(): void
    {
        [$fixture, $rows] = $this->ownedRows('postgres');
        $holder = $fixture->connection();
        $dsn = (string) getenv('ULTRA_TEST_POSTGRES_DSN');
        $table = $fixture->tableName;
        $lockedOwner = ['tenant' => 'locked', 'owner' => 'order'];
        $rows->expectSameRowKeysForOwner($lockedOwner, []);
        $worker = null;

        $holder->beginTransaction();
        try {
            $fixture->unit($rows)->flush();
            $fixture->seed([...$lockedOwner, 'id' => 'new']);
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $table, $lockedOwner): void {
                $connection = PostgresConnectionSupport::connection($dsn);
                try {
                    $adapter = new PostgresMappedTableAdapter($connection);
                    $rows = $adapter->compileRowSet(
                        new MappedRowSetDefinition(
                            $table,
                            ['tenant', 'owner', 'id'],
                            ['tenant', 'owner', 'id'],
                            ownerColumns: ['tenant', 'owner'],
                        ),
                    )();
                    $unit = new MappedTableUnitOfWork([$table => $rows], $adapter);
                    $rows->expectSameRowKeysForOwner(['tenant' => 'other', 'owner' => 'order'], []);
                    $rows->expectSameRowKeysForOwner($lockedOwner, []);
                    $connection->transactional(static function () use ($connection, $unit): void {
                        $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                        checkpoint('ready', (int) $connection->fetchOne('SELECT pg_backend_pid()'));
                        $unit->flush();
                    });
                } finally {
                    $connection->close();
                }
            });
            self::assertWorkerWaitsForHolder($worker, $holder);

            $holder->commit();
            $outcome = $worker->join();
            static::assertSame(ConcurrencyException::class, $outcome->exceptionClass(), $outcome->exceptionMessage());
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($holder);
        }
    }

    /** @return iterable<string, array{string, string, array<int, string>}> */
    public static function orderedTargetLocks(): iterable
    {
        yield 'guarded updates' => ['update', 'update', [2 => 'done', 10 => 'done']];
        yield 'different update column lists' => ['update', 'update with note', [2 => 'done', 10 => 'done']];
        yield 'heterogeneous guarded deletes' => ['delete by status', 'delete by note', []];
        yield 'owner reconciliation cleanup' => ['reconcile', 'reconcile', []];
        yield 'check-only rows' => ['check', 'check', [2 => 'pending', 10 => 'pending']];
        yield 'update and check' => ['update', 'check', [2 => 'done', 10 => 'pending']];
        yield 'update and delete' => ['update', 'delete by note', [2 => 'done']];
        yield 'existing upsert and delete' => ['upsert', 'delete by note', [2 => 'done']];
        yield 'replacement and owner cleanup' => ['replace', 'reconcile', [2 => 'done']];
    }

    /** @param array<int, string> $expectedRows */
    #[DataProvider('orderedTargetLocks')]
    #[Group('slow')]
    public function test_postgres_flush_locks_target_rows_in_primary_key_order(
        string $firstOperation,
        string $secondOperation,
        array $expectedRows,
    ): void {
        $fixture = $this->fixture('postgres', ['tenant', 'owner', 'id'], columnTypes: ['id' => ColumnType::Int32]);
        $holder = $fixture->connection();
        $dsn = (string) getenv('ULTRA_TEST_POSTGRES_DSN');
        $table = $fixture->tableName;
        $quotedTable = $holder->quoteSingleIdentifier($table);
        // Heap order and PHP key fingerprints put 10 before 2, unlike PostgreSQL's integer key order.
        $fixture->seed(['tenant' => 'tenant', 'owner' => 'beta', 'id' => 10, 'status' => 'pending']);
        $fixture->seed(['tenant' => 'tenant', 'owner' => 'alpha', 'id' => 2, 'status' => 'pending']);
        $fixture->seed(['tenant' => '0', 'owner' => '0', 'id' => 0, 'status' => 'untouched']);
        $holder->executeStatement("INSERT INTO {$quotedTable} (tenant, owner, id)
            SELECT 'outside', 'outside', sequence FROM generate_series(100, 299) AS sequence");
        $holder->executeStatement("ANALYZE {$quotedTable}");
        $worker = null;

        $holder->beginTransaction();
        try {
            static::assertSame(
                '2',
                (string) $holder->fetchOne("SELECT id FROM {$quotedTable} WHERE id = 2 FOR UPDATE"),
            );
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $table, $firstOperation, $secondOperation): void {
                $connection = PostgresConnectionSupport::connection($dsn);
                try {
                    $adapter = new PostgresMappedTableAdapter($connection);
                    $rows = $adapter->compileRowSet(
                        new MappedRowSetDefinition(
                            $table,
                            ['tenant', 'owner', 'id', 'status', 'note'],
                            ['tenant', 'owner', 'id'],
                            codecs: ['id' => new IntegerCodec()],
                            ownerColumns: ['tenant', 'owner'],
                        ),
                    )();
                    $unit = new MappedTableUnitOfWork([$table => $rows], $adapter);
                    foreach ([2 => ['alpha', $firstOperation], 10 => ['beta', $secondOperation]] as $id => [
                        $owner,
                        $operation,
                    ]) {
                        $scope = ['tenant' => 'tenant', 'owner' => $owner];
                        if ('reconcile' === $operation) {
                            $rows->reconcileForOwner($scope, []);
                            continue;
                        }
                        $row = $rows->withKey([...$scope, 'id' => $id]);
                        match ($operation) {
                            'update' => $row->expectColumnValue('status', 'pending')->setColumn('status', 'done'),
                            'update with note' => $row->expectColumnValue('status', 'pending')->setColumns([
                                'status' => 'done',
                                'note' => 'written',
                            ]),
                            'delete by status' => $row->expectColumnValue('status', 'pending')->delete(),
                            'delete by note' => $row->expectColumnValue('note', null)->delete(),
                            'check' => $row->expectColumnValue('status', 'pending'),
                            'upsert' => $row->upsert()->setColumn('status', 'done'),
                            'replace' => $row->expectPresent()->delete()->insert()->setColumn('status', 'done'),
                        };
                    }
                    $connection->transactional(static function () use ($connection, $unit): void {
                        // The executor must sort its target locks even when it scans the heap in insertion order.
                        foreach ([
                            'enable_indexscan',
                            'enable_indexonlyscan',
                            'enable_bitmapscan',
                            'enable_nestloop',
                            'enable_mergejoin',
                        ] as $setting) {
                            $connection->executeStatement("SET LOCAL {$setting} = off");
                        }
                        checkpoint('ready', (int) $connection->fetchOne('SELECT pg_backend_pid()'));
                        $unit->flush();
                    });
                } finally {
                    $connection->close();
                }
            });
            self::assertWorkerWaitsForHolder($worker, $holder);

            static::assertSame(
                ['0', '10'],
                array_map(
                    strval(...),
                    $holder->fetchFirstColumn(
                        "SELECT id FROM {$quotedTable} WHERE id IN (0, 10) ORDER BY id FOR UPDATE NOWAIT",
                    ),
                ),
            );
            $holder->commit();
            $outcome = $worker->join();
            static::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            static::assertSame(
                $expectedRows,
                $holder->fetchAllKeyValue("SELECT id, status FROM {$quotedTable} WHERE id IN (2, 10) ORDER BY id"),
            );
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($holder);
        }
    }

    private static function assertWorkerWaitsForHolder(Worker $worker, Connection $holder): void
    {
        $holderPid = (int) $holder->fetchOne('SELECT pg_backend_pid()');
        $waitingPid = $worker->awaitCheckpoint('ready')->payload;
        $worker->release('ready');

        $deadline = microtime(true) + 5.0;
        do {
            $blocked =
                (int) $holder->fetchOne('SELECT count(*) FROM unnest(pg_blocking_pids(CAST(? AS INTEGER))) AS blocker(pid) WHERE pid = ?', [
                    $waitingPid,
                    $holderPid,
                ]);
            $outcome = $worker->outcome();
            if (1 === $blocked || null !== $outcome) {
                break;
            }
            usleep(1_000);
        } while (microtime(true) < $deadline);
        static::assertSame(
            1,
            $blocked,
            'The worker must wait for the holding transaction. ' . $outcome?->exceptionMessage(),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function transactionScopedObservations(): iterable
    {
        yield 'absence' => ['absence'];
        yield 'membership' => ['membership'];
    }

    #[DataProvider('transactionScopedObservations')]
    public function test_postgres_observation_locks_require_an_active_transaction(string $expectation): void
    {
        $fixture = $this->fixture('postgres', allowAbsentObservations: 'absence' === $expectation);
        if ('absence' === $expectation) {
            $fixture->rows->withKey('row')->expectAbsent();
        } else {
            $fixture->rows->expectSameRowKeys([]);
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Mapped table flush requires an active transaction.');
        $fixture->unit()->flush();
    }
}
