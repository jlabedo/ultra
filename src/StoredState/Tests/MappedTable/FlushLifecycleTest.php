<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Tests\Support\RecordingRowSetStorage;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres_DBAL\Pipeline;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class FlushLifecycleTest extends RowSetTestCase
{
    public function test_preparation_performs_no_io_and_flush_uses_a_sorted_immutable_snapshot(): void
    {
        $adapter = new RecordingRowSetStorage();
        [$rows, $unit] = $adapter->assemble();
        static::assertFalse($rows->hasPendingChanges());
        $rows->reconcileRows([
            new MappedRow(new MappedKey(['id' => 'second']), ['status' => 'second']),
            new MappedRow(new MappedKey(['id' => 'first']), ['status' => 'first']),
        ]);
        $snapshot = $rows->updatePlan();
        static::assertTrue($rows->hasPendingChanges());
        static::assertSame(0, $adapter->reads);
        static::assertSame([], $adapter->batches);
        $rows->withKey('first')->setColumn('status', 'changed');
        $unit->flush();
        static::assertCount(1, $adapter->batches);
        static::assertSame(
            ['first', 'second'],
            array_map(static fn($plan) => $plan->key->value('id'), $adapter->batches[0]->rowUpdates),
        );
        static::assertSame(['status' => 'changed'], $adapter->batches[0]->rowUpdates[0]->setColumns);
        static::assertFalse($rows->hasPendingChanges());
        $unit->flush();
        static::assertCount(1, $adapter->batches);
        static::assertSame(['status' => 'first'], $snapshot->rowUpdates[0]->setColumns);
        static::assertSame(
            ['first', 'second'],
            array_map(static fn($key) => $key->value('id'), $snapshot->memberships[0]->retainedRowKeys),
        );
        static::assertFalse($rows->hasPendingChanges());
    }

    public function test_postgres_can_bind_and_buffer_text_keys_without_opening_the_connection(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1]);
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($connection));
        $rows = $adapter->compileRowSet(
            new TableDefinition('documents', columns: [new ColumnDefinition('id', type: 'text')], primaryKey: ['id']),
        )();
        $rows->withKey('clé')->insert();

        static::assertSame(['id' => 'clé'], $rows->updatePlan()->rowUpdates[0]->key->values);
        static::assertFalse($connection->isConnected());
    }

    public function test_pipeline_rejects_an_incompatible_driver_before_applying_changes(): void
    {
        $connection = PostgresConnectionSupport::connection(self::postgresDsn('pdo-pgsql'));
        $adapter = new PostgresMappedTableAdapter(new Pipeline($connection)->connection());
        $rows = $adapter->compileRowSet(
            new TableDefinition('documents', columns: [new ColumnDefinition('id', type: 'text')], primaryKey: ['id']),
        )();
        $rows->withKey('doc')->insert();
        $unit = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
        static::assertFalse($connection->isConnected());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Ultra PostgreSQL DBAL driver');
        $connection->transactional($unit->flush(...));
    }

    #[TestWith([0, 0], 'first pipeline')]
    #[TestWith([64, 1], 'after a full pipeline')]
    #[TestWith([1, 1_048_576], 'after an oversized statement')]
    public function test_pipeline_sql_failure_identifies_the_command_and_does_not_replay_pending_work(
        int $prefix,
        int $bytes,
    ): void {
        $fixture = $this->fixture('pipeline');
        $db = $fixture->connection();
        $db->executeStatement('ALTER TABLE ' . $fixture->tableName . ' ADD UNIQUE (status)');
        $fixture->seed(['id' => 'existing', 'status' => 'busy']);
        $rows = $fixture->rows;
        for ($i = 0; $i < $prefix; ++$i) {
            // Alternating columns force separate statements in key order.
            $rows
                ->withKey(sprintf('0-%02d', $i))
                ->upsert()
                ->setColumn(0 === ($i % 2) ? 'version_a' : 'version_b', str_repeat('x', $bytes));
        }
        $rows->withKey('a')->upsert()->setColumn('note', 'first');
        $rows->withKey('b')->upsert()->setColumn('status', 'busy');
        $rows->withKey('c')->upsert()->setColumn('note', 'last');

        try {
            $fixture->flush();
            static::fail('The second upsert must violate the unique constraint.');
        } catch (DatabaseException $error) {
            static::assertSame(['b', 'busy'], $error->params);
            $native = $error->getPrevious();
            static::assertInstanceOf(PostgresException::class, $native);
            static::assertSame(1, $native->pipelineIndex);
            static::assertTrue($rows->hasPendingChanges());
        }

        $fixture->unit()->clear();
        $rows->withKey('d')->upsert()->setColumn('status', 'free');
        $fixture->flush();
        static::assertSame(
            ['d', 'existing'],
            $db->fetchFirstColumn('SELECT id FROM ' . $fixture->tableName . ' ORDER BY id'),
        );
    }

    #[TestWith([1], 'strict validation')]
    #[TestWith([64], 'batched validation')]
    public function test_named_statements_are_shared_across_groups_and_released_after_success_and_conflict(int $size): void
    {
        $fixture = $this->pipelineFixture($size);
        $db = $fixture->connection();
        $table = $fixture->tableName;
        $db->executeStatement(<<<SQL
            INSERT INTO {$table} (id, status)
            SELECT lpad(i::text, 3, '0'), 'ready' FROM generate_series(1, 130) AS i
            SQL);
        // Record the statement actually executing each update, including across pipeline boundaries.
        $db->executeStatement(<<<'SQL'
            CREATE FUNCTION pg_temp.record_statement() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                SELECT name INTO NEW.version_a FROM pg_prepared_statements WHERE statement = current_query();
                RETURN NEW;
            END
            $$
            SQL);
        $db->executeStatement(
            "CREATE TRIGGER record_statement BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION pg_temp.record_statement()",
        );

        $db->beginTransaction();
        for ($i = 1; $i <= 130; ++$i) {
            $id = sprintf('%03d', $i);
            $fixture
                ->rows
                ->withKey($id)
                ->expectColumnValue('status', 'ready')
                ->setColumn(0 === ($i % 2) ? 'note' : 'version_b', $id);
        }
        $fixture->unit()->flush();
        static::assertSame(0, $db->fetchOne('SELECT count(*) FROM pg_prepared_statements'));
        static::assertSame(130, $db->fetchOne("SELECT count(*) FROM {$table} WHERE coalesce(note, version_b) = id"));
        static::assertSame(128, $db->fetchOne("SELECT count(version_a) FROM {$table}"));
        static::assertSame(2, $db->fetchOne("SELECT count(DISTINCT version_a) FROM {$table}"));

        foreach (['001', '002', '003', '004'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->expectColumnValue('status', '003' === $id ? 'stale' : 'ready')
                ->setColumn(0 === ((int) $id % 2) ? 'note' : 'version_b', 'changed');
        }
        try {
            $fixture->unit()->flush();
            static::fail('The second execution of the first template must conflict.');
        } catch (ConcurrencyException $error) {
            static::assertStringContainsString('Conditional update failed', $error->getMessage());
            static::assertSame(0, $db->fetchOne('SELECT count(*) FROM pg_prepared_statements'));
            static::assertSame('changed', $db->fetchOne("SELECT version_b FROM {$table} WHERE id = '001'"));
            static::assertSame(
                1 === $size ? '004' : 'changed',
                $db->fetchOne("SELECT note FROM {$table} WHERE id = '004'"),
            );
        } finally {
            $db->rollBack();
        }
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    public function test_pipeline_rejects_non_positive_sizes_before_opening_a_connection(int $size): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1]);
        $this->expectException(\InvalidArgumentException::class);
        new PostgresMappedTableAdapter(new Pipeline($db)->connection($size));
    }

    public function test_an_application_pipeline_spans_the_late_flush_transaction_and_checks_conflicts_before_return(): void
    {
        $session = PostgresConnectionSupport::connection(self::postgresDsn('ultra-pgsql'));
        $db = new Pipeline($session)->connection();
        $fixture = $this->fixture('pipeline', storage: $session, adapter: new PostgresMappedTableAdapter($db));
        $unit = new UnitOfWork($fixture->unit(), $db->transactions());
        $db->pipeline(static function () use ($fixture, $unit, $db): void {
            $unit->run(static function () use ($fixture, $unit): void {
                static::assertFalse($unit->isTransactionActive());
                $fixture->rows->withKey('first')->insert();
            });
            static::assertFalse($unit->isTransactionActive());
            $reached = false;
            try {
                $unit->run(static function () use ($fixture, $unit, &$reached): void {
                    $fixture->rows->withKey('first')->insert();
                    $unit->flush();
                    $reached = true;
                });
                static::fail('A duplicate insert must fail the flush.');
            } catch (ConcurrencyException) {
                static::assertFalse($reached);
            }
            static::assertFalse($unit->isTransactionActive());
            static::assertSame(
                1,
                $db
                    ->query('SELECT count(*) FROM ' . $fixture->tableName)
                    ->await()
                    ->fetchOne(),
            );
        });
    }

    public function test_pipeline_leaves_an_sql_error_for_the_transaction_owner_to_roll_back(): void
    {
        $fixture = $this->fixture('pipeline');
        $db = $fixture->connection();
        $db->executeStatement('ALTER TABLE ' . $fixture->tableName . ' ADD UNIQUE (status)');
        $db->beginTransaction();
        $fixture->seed(['id' => 'existing', 'status' => 'busy']);
        $fixture->rows->withKey('new')->insert()->setColumn('status', 'busy');
        try {
            $fixture->unit()->flush();
            static::fail('An unrelated unique violation must remain a database error.');
        } catch (DatabaseException $error) {
            static::assertSame('23505', $error->sqlState);
            static::assertSame(1, $db->getTransactionNestingLevel());
            try {
                $db->fetchOne('SELECT 1');
                static::fail('The caller must recover the failed transaction.');
            } catch (DriverException $aborted) {
                static::assertSame('25P02', $aborted->getSQLState());
            }
        } finally {
            $db->rollBack();
            $fixture->unit()->clear();
        }
        static::assertFalse($fixture->stored('existing'));
        static::assertFalse($fixture->stored('new'));
    }

    public function test_failed_local_validation_discards_queued_locks_before_the_next_flush(): void
    {
        $first = $this->fixture('pipeline', protectAbsentKeys: true);
        $second = $this->fixture('pipeline', storage: $first->storage, adapter: $first->adapter);
        $unit = new MappedTableUnitOfWork(['a' => $first->rows, 'b' => $second->rows], $first->adapter);
        $first->rows->withKey('create')->insert();
        $second->rows->withKey('missing')->expectAbsent();
        try {
            $first->flush($unit);
            static::fail('The second table requires absence protection.');
        } catch (\LogicException $error) {
            static::assertStringContainsString('protectAbsentKeys', $error->getMessage());
        }

        $unit->clear();
        $second->rows->withKey('ok')->upsert();
        $db = $first->connection();
        $db->transactional(static function () use ($unit, $db): void {
            $unit->flush();
            static::assertSame(
                0,
                (int) $db->fetchOne(
                    "SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'",
                ),
            );
        });
    }

    public function test_key_only_observation_reads_once_and_flushes_an_absence_check(): void
    {
        $adapter = new RecordingRowSetStorage();
        [$rows, $unit] = $adapter->assemble();
        $row = $rows->withKey(['id' => 'missing']);
        static::assertSame(0, $adapter->reads);
        static::assertFalse($rows->hasPendingChanges());

        static::assertNull($row->observe([]));
        static::assertSame([['id']], $adapter->rowProjections);
        static::assertTrue($rows->hasPendingChanges());
        $unit->flush();
        static::assertSame(RowUpdatePlan::EXPECTED_ABSENT, $adapter->batches[0]->rowUpdates[0]->expectedPresence);
        static::assertFalse($rows->hasPendingChanges());
    }

    public function test_old_handles_cannot_begin_new_work_after_clear(): void
    {
        $rows = $this->fixture()->rows;
        $row = $rows->withKey('row');
        $rows->clear();

        $this->expectException(\LogicException::class);
        try {
            $row->insert();
        } finally {
            static::assertFalse($rows->hasPendingChanges());
        }
    }

    #[DataProvider('backends')]
    public function test_cancelling_an_insertion_needs_no_transaction_and_flush_discards_the_local_overlay(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'stored']);
        $row = $fixture->rows->withKey('row');
        $row->insert()->setColumn('status', 'local')->delete()->delete();
        static::assertNull($row->get(['status']));
        static::assertFalse($fixture->unit()->hasPendingChanges());

        $fixture->unit()->flush();

        static::assertSame(['status' => 'stored'], $fixture->rows->withKey('row')->get(['status']));
    }

    #[DataProvider('flushBackends')]
    public function test_successive_flushes_consume_writes_membership_and_expectations(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $rows->expectSameRowKeys([]);
        $rows->withKey('first')->expectAbsent()->insert()->setColumn('status', 'new');
        $rows->reconcileRows([new MappedRow(new MappedKey(['id' => 'first']), ['status' => 'new'])]);

        $unit = $fixture->unit();
        $fixture->storage->beginTransaction();
        $unit->flush();
        static::assertTrue($fixture->storage->isTransactionActive());
        static::assertFalse($rows->hasPendingChanges());
        static::assertSame(['status' => 'new'], $rows->withKey('first')->get(['status']));
        // A second flush must neither replay the insert nor reconcile away a later row.
        $fixture->seed(['id' => 'later', 'status' => 'untouched']);
        $unit->flush();
        static::assertSame(['status' => 'untouched'], $fixture->stored('later', ['status']));

        $rows->withKey('first')->expectColumnValue('status', 'new')->setColumn('status', 'changed');
        $unit->flush();
        $unit->flush();
        static::assertFalse($rows->hasPendingChanges());
        static::assertSame(['status' => 'changed'], $rows->withKey('first')->get(['status']));
        $fixture->storage->rollBack();
        static::assertFalse($fixture->stored('first'));
        static::assertFalse($fixture->stored('later'));
        static::assertFalse($rows->hasPendingChanges());
    }

    public function test_observations_and_unchanged_updates_flush_as_checks_without_writes(): void
    {
        $adapter = new RecordingRowSetStorage();
        [$rows, $unit] = $adapter->assemble();
        $rows->withKey('absent')->expectAbsent();
        $rows->withKey('present')->expectPresent();
        $rows
            ->withKey('unchanged')
            ->expectColumnValues(['status' => 'pending', 'note' => null])
            ->setColumns(['status' => 'pending', 'note' => null]);
        $rows->withKey('changed')->expectColumnValue('status', 'pending')->setColumn('status', 'paid');
        $unit->flush();
        $plans = $adapter->batches[0]->rowUpdates;
        static::assertSame(
            [
                RowUpdatePlan::MODE_EXPECT,
                RowUpdatePlan::MODE_UPDATE,
                RowUpdatePlan::MODE_EXPECT,
                RowUpdatePlan::MODE_EXPECT,
            ],
            array_column($plans, 'mode'),
        );
        static::assertSame([false, true, false, false], array_map(static fn($plan) => $plan->writes(), $plans));
        static::assertSame([], $plans[3]->setColumns);
        static::assertSame(['status' => 'pending', 'note' => null], $plans[3]->expectedColumns);
    }

    #[DataProvider('backends')]
    public function test_clear_discards_all_local_writes_membership_and_expectations(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'existing', 'status' => 'pending']);
        $rows = $fixture->rows;
        $rows->expectSameRowKeys(['existing']);
        $rows->withKey('existing')->expectColumnValue('status', 'pending')->setColumn('status', 'changed');
        $rows->withKey('added')->expectAbsent()->setColumn('status', 'new');
        $rows->expectSameRowKeys(['existing', 'added']);
        $rows->reconcileRows([]);
        static::assertTrue($rows->hasPendingChanges());
        static::assertNull($rows->withKey('existing')->get([]));
        static::assertNull($rows->withKey('added')->get([]));
        $rows->clear();
        static::assertFalse($rows->hasPendingChanges());
        static::assertSame(['status' => 'pending'], $rows->withKey('existing')->get(['status']));
        $fixture->seed(['id' => 'existing', 'status' => 'concurrent']);
        $fixture->seed(['id' => 'added', 'status' => 'other']);
        $fixture->flush();
        static::assertSame(['status' => 'concurrent'], $fixture->stored('existing', ['status']));
        static::assertSame(['status' => 'other'], $fixture->stored('added', ['status']));
    }

    #[DataProvider('backends')]
    public function test_unchanged_updates_still_reject_concurrent_value_changes(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'pending']);
        $fixture->rows->withKey('row')->expectColumnValue('status', 'pending')->setColumn('status', 'pending');
        $fixture->seed(['id' => 'row', 'status' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    public function test_unchanged_updates_do_not_rewrite_the_postgres_row(): void
    {
        $fixture = $this->fixture('postgres');
        $fixture->seed(['id' => 'row', 'status' => 'pending']);
        $connection = $fixture->connection();
        $sql = 'SELECT xmin::text FROM ' . $connection->quoteSingleIdentifier($fixture->tableName);
        $before = $connection->fetchOne($sql);
        $fixture->rows->withKey('row')->expectColumnValue('status', 'pending')->setColumn('status', 'pending');
        $fixture->flush();
        static::assertSame($before, $connection->fetchOne($sql));
    }

    #[DataProvider('flushBackends')]
    public function test_external_transactions_roll_back_partial_writes_on_a_conflict(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'first', 'status' => 'pending']);
        $fixture->seed(['id' => 'second', 'status' => 'pending']);
        $fixture->rows->withKey('first')->expectColumnValue('status', 'pending')->setColumn('status', 'active');
        $fixture->rows->withKey('second')->expectColumnValue('status', 'stale')->setColumn('status', 'active');
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'pending'], $fixture->stored('first', ['status']));
            static::assertSame(['status' => 'pending'], $fixture->stored('second', ['status']));
            static::assertFalse($fixture->storage->isTransactionActive());
            static::assertTrue($fixture->rows->hasPendingChanges());
        }
    }

    #[DataProvider('flushBackends')]
    public function test_flush_itself_does_not_open_or_roll_back_a_transaction(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'first', 'status' => 'pending']);
        $fixture->seed(['id' => 'second', 'status' => 'pending']);
        $fixture->rows->withKey('first')->setColumn('status', 'active');
        $fixture->rows->withKey('second')->expectColumnValue('status', 'stale')->setColumn('status', 'active');
        $fixture->storage->beginTransaction();
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->unit()->flush();
        } finally {
            static::assertSame(['status' => 'active'], $fixture->stored('first', ['status']));
            static::assertSame(['status' => 'pending'], $fixture->stored('second', ['status']));
            static::assertTrue($fixture->storage->isTransactionActive());
            $fixture->storage->rollBack();
            static::assertSame(['status' => 'pending'], $fixture->stored('first', ['status']));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function transactionEndings(): iterable
    {
        yield 'commit' => ['commit'];
        yield 'rollback' => ['rollBack'];
    }

    #[DataProvider('transactionEndings')]
    public function test_in_memory_transactions_keep_commits_and_restore_rollbacks(string $finish): void
    {
        $database = new InMemoryRowDatabase();
        $database->seedRow('rows', 'id', ['id' => 'row', 'status' => 'pending']);
        $database->beginTransaction();
        static::assertTrue($database->isTransactionActive());
        $database->writeRow('rows', 'id', ['id' => 'row', 'status' => 'active']);
        $database->{$finish}();
        static::assertSame('commit' === $finish ? 'active' : 'pending', $database->row('rows', 'id', 'row')['status']);
        static::assertFalse($database->isTransactionActive());
    }

    #[DataProvider('transactionEndings')]
    public function test_ending_an_in_memory_transaction_requires_an_active_one(string $finish): void
    {
        $database = new InMemoryRowDatabase();
        $this->expectException(\LogicException::class);
        $database->{$finish}();
    }
}
