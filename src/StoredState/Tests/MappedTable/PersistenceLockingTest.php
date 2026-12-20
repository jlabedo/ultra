<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\RowMapping;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\TableDefinition;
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
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($other));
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
            } catch (PostgresException $exception) {
                static::assertSame('55P03', $exception->sqlState);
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

    public function test_a_pipeline_conflict_keeps_check_locks_until_the_caller_rolls_back(): void
    {
        $fixture = $this->fixture('pipeline');
        $fixture->seed(['id' => 'read', 'status' => 'open']);
        $fixture->rows->withKey('read')->expectColumnValue('status', 'open');
        $fixture->rows->withKey('missing')->setColumn('status', 'closed');
        $connection = $fixture->connection();
        $connection->beginTransaction();
        try {
            $fixture->unit()->flush();
            static::fail('A missing row must reject the update.');
        } catch (ConcurrencyException) {
            $other = PostgresConnectionSupport::sharedConnection(self::postgresDsn(null), 'competing');
            $sql = 'SELECT id FROM ' . $fixture->tableName . ' FOR UPDATE NOWAIT';
            try {
                $other->fetchOne($sql);
                static::fail('The earlier row check must still hold its lock.');
            } catch (DriverException $error) {
                static::assertSame('55P03', $error->getSQLState());
            }
        } finally {
            $connection->rollBack();
            $fixture->unit()->clear();
        }
        static::assertSame('read', $other->fetchOne($sql));
    }

    public function test_two_transactions_can_flush_an_absence_check_for_the_same_key(): void
    {
        $fixture = $this->fixture('postgres', protectAbsentKeys: true);
        $connection = $fixture->connection();
        $other = PostgresConnectionSupport::connection((string) getenv('ULTRA_TEST_POSTGRES_DSN'));
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($other));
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
        yield 'absent row versus delete if present then insert' => ['absent', 'replace-if-present', true];
    }

    #[DataProvider('competingWrites')]
    public function test_a_flushed_observation_blocks_competing_writes_until_its_transaction_ends(
        string $expectation,
        string $operation,
        bool $protectAbsentKeys,
    ): void {
        $fixture = $this->fixture('postgres', protectAbsentKeys: $protectAbsentKeys);
        $connection = $fixture->connection();
        if ('present' === $expectation) {
            $fixture->seed(['id' => 'row', 'status' => 'pending']);
            $fixture->rows->withKey('row')->expectColumnValue('status', 'pending');
        } else {
            $fixture->rows->withKey('row')->expectAbsent();
        }
        $other = PostgresConnectionSupport::connection((string) getenv('ULTRA_TEST_POSTGRES_DSN'));
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($other));
        $competing = $fixture->newRows($adapter);
        $writer = new MappedTableUnitOfWork([$fixture->tableName => $competing], $adapter);
        if ('update' === $operation) {
            $competing->withKey('row')->setColumn('status', 'paid');
        } elseif ('replace-if-present' === $operation) {
            $competing->withKey('row')->deleteIfPresent()->insert()->setColumn('status', 'paid');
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
            } catch (PostgresException $exception) {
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
    public static function creationLockCases(): iterable
    {
        foreach ([true, false] as $protected) {
            foreach (['insert', 'upsert'] as $operation) {
                yield ($protected ? 'protected' : 'unprotected') . ' ' . $operation => [$protected, $operation];
            }
        }
    }

    #[DataProvider('creationLockCases')]
    public function test_row_mapping_controls_creation_locks(bool $protected, string $operation): void
    {
        $fixture = $this->fixture('postgres', ['tenant', 'id'], protectAbsentKeys: $protected);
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
    #[TestWith([false], 'DBAL')]
    #[TestWith([true], 'pipeline')]
    public function test_owner_membership_reads_inserts_committed_while_waiting_for_its_lock(bool $pipeline): void
    {
        [$fixture, $rows] = $this->ownedRows('postgres');
        $holder = $fixture->connection();
        $dsn = self::postgresDsn($pipeline ? 'ultra-pgsql' : null);
        $table = $fixture->tableName;
        $lockedOwner = ['tenant' => 'locked', 'owner' => 'order'];
        $rows->expectSameRowKeysForOwner($lockedOwner, []);
        $worker = null;

        $holder->beginTransaction();
        try {
            $fixture->unit($rows)->flush();
            $fixture->seed([...$lockedOwner, 'id' => 'new']);
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $table, $lockedOwner, $pipeline): void {
                $connection = PostgresConnectionSupport::connection($dsn);
                try {
                    $adapter = new PostgresMappedTableAdapter(
                        $pipeline
                            ? new DoctrineConnection($connection, pipelineSize: 64)
                            : new DoctrineConnection($connection),
                    );
                    $rows = $adapter->compileRowSet(
                        new TableDefinition(
                            $table,
                            columns: [
                                new ColumnDefinition('tenant', type: 'text'),
                                new ColumnDefinition('owner', type: 'text'),
                                new ColumnDefinition('id', type: 'text'),
                            ],
                            primaryKey: ['tenant', 'owner', 'id'],
                            attributes: [new RowMapping(ownerColumns: ['tenant', 'owner'])],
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
            $this->awaitBlockedWorker($holder, $worker);

            $holder->commit();
            $outcome = $worker->join();
            static::assertSame(ConcurrencyException::class, $outcome->exceptionClass(), $outcome->exceptionMessage());
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($holder);
        }
    }

    #[Group('slow')]
    public function test_a_waiting_json_update_uses_the_document_committed_by_the_lock_holder(): void
    {
        $fixture = $this->fixture('postgres');
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', ['n' => 10]);
        $fixture->flush();
        $holder = $fixture->connection();
        $dsn = (string) getenv('ULTRA_TEST_POSTGRES_DSN');
        $table = $fixture->tableName;
        $worker = null;
        $holder->beginTransaction();
        try {
            $fixture
                ->rows
                ->withKey('doc')
                ->mergeJsonObject('payload', ['first' => true])
                ->incrementJsonKey('payload', 'n', 2);
            $fixture->unit()->flush();
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $table): void {
                $connection = PostgresConnectionSupport::connection($dsn);
                try {
                    $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($connection));
                    $rows = $adapter->compileRowSet(
                        new TableDefinition(
                            $table,
                            columns: [
                                new ColumnDefinition('id', type: 'text'),
                                new ColumnDefinition('payload', type: 'jsonb', nullable: true),
                            ],
                            primaryKey: ['id'],
                        ),
                    )();
                    $rows
                        ->withKey('doc')
                        ->incrementJsonKey('payload', 'n', -3)
                        ->mergeJsonObject('payload', ['second' => true])
                        ->setColumn('payload', ['stale' => true], when: RowCondition::equals('payload', [
                            'n' => 7,
                            'second' => true,
                        ]));
                    $unit = new MappedTableUnitOfWork([$table => $rows], $adapter);
                    $connection->transactional(static function () use ($connection, $unit): void {
                        $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                        checkpoint('ready', (int) $connection->fetchOne('SELECT pg_backend_pid()'));
                        $unit->flush();
                    });
                } finally {
                    $connection->close();
                }
            });
            $this->awaitBlockedWorker($holder, $worker);
            $holder->commit();
            $outcome = $worker->join();
            static::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            static::assertEquals(
                ['payload' => ['n' => 9, 'first' => true, 'second' => true]],
                $fixture->stored('doc', ['payload']),
            );
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($holder);
        }
    }

    private function awaitBlockedWorker(Connection $holder, Worker $worker): void
    {
        $waitingPid = $worker->awaitCheckpoint('ready')->payload;
        $worker->release('ready');
        $deadline = microtime(true) + 5.0;
        do {
            $blocked =
                (int) $holder->fetchOne('SELECT count(*) FROM unnest(pg_blocking_pids(CAST(? AS INTEGER))) AS blocker(pid) WHERE pid = pg_backend_pid()', [
                    $waitingPid,
                ]);
            if (1 === $blocked || null !== $worker->outcome()) {
                break;
            }
            usleep(1_000);
        } while (microtime(true) < $deadline);
        static::assertSame(1, $blocked, 'The competing writer must be waiting for this transaction.');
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
        $fixture = $this->fixture('postgres', protectAbsentKeys: 'absence' === $expectation);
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
