<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use MappedTableSqlExample\Inspection;
use MappedTableSqlExample\Inspector;
use MappedTableSqlExample\Scenario;
use MappedTableSqlExample\TextReport;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Ultra\MappedTable\Codec\IntegerCodec;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedRowSetDefinition;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Schema\SchemaRowSet;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SqlType;
use Ultra\Schema\TableDefinition;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceEntry;
use Ultra\Testing\SqlTraceMiddleware;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNothing]
final class SqlInspectionTest extends TestCase
{
    private Connection $connection;
    private SqlTrace $trace;
    private string $dsn;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 4) . '/examples/mapped-table-sql/bootstrap.php';
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            static::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to inspect MappedRowSet SQL.');
        }
        $this->dsn = $dsn;
        $this->trace = new SqlTrace();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new SqlTraceMiddleware($this->trace)]);
        $this->connection = PostgresConnectionSupport::connection($dsn, $configuration);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    public function test_increment_writes_batch_by_shape_after_ordered_locking(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE stock (id TEXT PRIMARY KEY, units INTEGER NOT NULL,
                event_count BIGINT NOT NULL, tags TEXT[], payload JSONB)');
        $this->connection->executeStatement("INSERT INTO stock VALUES ('a', 20, 1), ('c', 30, 2), ('d', 40, 3)");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $schema = new SchemaDefinition([
            new TableDefinition(
                'stock',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('units', type: ColumnType::Int32),
                    new ColumnDefinition('event_count', type: ColumnType::Int64),
                    new ColumnDefinition('tags', type: 'text[]', nullable: true),
                    new ColumnDefinition('payload', type: ColumnType::Jsonb, nullable: true),
                ],
                primaryKey: ['id'],
            ),
        ]);
        $rows = $adapter->compileRowSet(SchemaRowSet::fromTable($schema, 'stock'))();
        $unit = new MappedTableUnitOfWork(['stock' => $rows], $adapter);
        $this->trace->clear();

        $rows->withKey('a')->upsert()->incrementColumn('units', -2)->incrementColumn('event_count', 1);
        $rows->withKey('a')->incrementColumn('units', -1);
        $rows->withKey('b')->upsert()->incrementColumn('event_count', 1)->incrementColumn('units', 2);
        $rows
            ->withKey('c')
            ->expectColumnValue('payload', null)
            ->setColumn('tags', ['one'])
            ->incrementColumn('units', 3);
        $rows
            ->withKey('d')
            ->expectColumnValue('payload', null)
            ->incrementColumn('units', -4)
            ->setColumn('tags', ['two', 'three']);
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(3, $sql);
        static::assertStringContainsString('ORDER BY mapped_target."id" FOR UPDATE', $sql[0]);
        static::assertStringStartsWith('INSERT', $sql[1]);
        static::assertStringContainsString('VALUES (?, ?, ?), (?, ?, ?)', $sql[1]);
        static::assertStringStartsWith('UPDATE', $sql[2]);
        static::assertStringContainsString('(TRUE, ?, ?, ?, ?), (TRUE, ?, ?, ?, ?)', $sql[2]);
        static::assertSame(
            [
                ['id' => 'a', 'units' => 17, 'event_count' => 2, 'tags' => null],
                ['id' => 'b', 'units' => 2, 'event_count' => 1, 'tags' => null],
                ['id' => 'c', 'units' => 33, 'event_count' => 2, 'tags' => '{one}'],
                ['id' => 'd', 'units' => 36, 'event_count' => 3, 'tags' => '{two,three}'],
            ],
            $this->connection->fetchAllAssociative('SELECT id, units, event_count, tags FROM stock ORDER BY id'),
        );
    }

    public function test_plan_explains_merged_changes_and_trace_exposes_actual_batches_and_cleanup(): void
    {
        $inspection = $this->inspect('batch-writes');
        static::assertTrue($inspection->succeeded());
        static::assertSame(
            ['active', 'active'],
            array_column(array_column($inspection->plan->rowUpdates, 'setColumns'), 'status'),
        );
        $inserts = array_values(array_filter(
            $this->scenarioEntries($inspection),
            static fn(SqlTraceEntry $entry): bool => str_starts_with($entry->sql ?? '', 'INSERT'),
        ));
        static::assertCount(1, $inserts);
        static::assertSame(['a', 'active', 'b', 'active', 'c', 'note only'], array_values($inserts[0]->parameters));
        static::assertStringContainsString(
            'VALUES (?, ?, DEFAULT), (?, ?, DEFAULT), (?, DEFAULT, ?)',
            $inserts[0]->sql,
        );
        static::assertSame('commit', array_last($this->scenarioEntries($inspection))->operation);
        $this->assertCleanedUp($inspection);
        $report = TextReport::render($inspection);
        static::assertStringContainsString('Pending plan', $report);
        static::assertStringContainsString('[setup]', $report);
        static::assertStringContainsString('[cleanup]', $report);
        static::assertStringContainsString('Scenario: 1 SQL execution call(s)', $report);
        static::assertStringContainsString('Result: OK', $report);
    }

    public function test_check_only_scenario_keeps_pre_transaction_reads_and_locks_without_writes(): void
    {
        $inspection = $this->inspect('check-only');
        static::assertTrue($inspection->succeeded());
        static::assertSame(
            [RowUpdatePlan::MODE_EXPECT, RowUpdatePlan::MODE_EXPECT, RowUpdatePlan::MODE_EXPECT],
            array_column($inspection->plan->rowUpdates, 'mode'),
        );
        $entries = $this->scenarioEntries($inspection);
        static::assertStringStartsWith('SELECT', $entries[0]->sql);
        static::assertSame('begin', $entries[1]->operation);
        foreach ($entries as $entry) {
            if (null !== $entry->sql) {
                static::assertStringStartsWith('SELECT', $entry->sql);
            }
        }
        static::assertStringContainsString('FOR SHARE', implode('\n', array_column($entries, 'sql')));
        $this->assertCleanedUp($inspection);
    }

    public function test_keys_only_owner_reads_select_only_key_columns(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE owner_read_rows (owner_id TEXT, id TEXT, status TEXT, PRIMARY KEY (owner_id, id))',
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $schema = new SchemaDefinition([
            new TableDefinition(
                'owner_read_rows',
                columns: [
                    new ColumnDefinition('owner_id', type: ColumnType::Text),
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text, nullable: true),
                ],
                primaryKey: ['owner_id', 'id'],
            ),
        ]);
        $rows = $adapter->compileRowSet(SchemaRowSet::fromTable(
            $schema,
            'owner_read_rows',
            ownerColumns: ['owner_id'],
        ))();
        $this->trace->clear();

        $rows->rowsForOwner(['owner_id' => 'order'], []);

        $entries = $this->trace->entries();
        static::assertCount(1, $entries);
        static::assertStringStartsWith('SELECT "id", "owner_id" FROM', $entries[0]->sql);
    }

    /** @return iterable<string, array{int, int}> */
    public static function ownerMembershipBatches(): iterable
    {
        yield 'single owner' => [1, 1];
        yield 'several owners' => [3, 1];
        yield 'more than one batch' => [257, 2];
    }

    #[DataProvider('ownerMembershipBatches')]
    public function test_owner_membership_locks_precede_one_key_read_per_batch(int $ownerCount, int $batches): void
    {
        $table = 'owner_membership_rows';
        $this->connection->executeStatement(
            'CREATE TEMP TABLE owner_membership_rows
                (tenant TEXT, owner_id INTEGER, id TEXT, PRIMARY KEY (tenant, owner_id, id))',
        );
        $this->connection->executeStatement(
            "INSERT INTO owner_membership_rows
                SELECT 'current', owner_id, 'line' FROM generate_series(1, ?) AS owner_id WHERE owner_id % 2 = 1",
            [$ownerCount],
        );
        $this->connection->insert($table, ['tenant' => 'outside', 'owner_id' => 1, 'id' => 'outside']);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new MappedRowSetDefinition(
                $table,
                ['tenant', 'owner_id', 'id'],
                ['tenant', 'owner_id', 'id'],
                codecs: ['owner_id' => new IntegerCodec()],
                ownerColumns: ['tenant', 'owner_id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork([$table => $rows], $adapter);
        for ($ownerId = $ownerCount; $ownerId > 0; --$ownerId) {
            $owner = ['tenant' => 'current', 'owner_id' => $ownerId];
            $rows->expectSameRowKeysForOwner($owner, 1 === ($ownerId % 2) ? [[...$owner, 'id' => 'line']] : []);
        }
        $this->trace->clear();

        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2 * $batches, $sql);
        foreach (array_chunk($sql, 2) as [$lock, $read]) {
            static::assertStringContainsString('pg_advisory_xact_lock(', $lock);
            static::assertStringContainsString('"owner_membership_rows"', $read);
            static::assertStringNotContainsString('pg_advisory_xact_lock(', $read);
        }
    }

    #[Group('slow')]
    public function test_oversized_ordered_locks_bind_keys_and_owner_scopes_as_arrays(): void
    {
        $table = 'large_lock_requests';
        $fixedKeys = array_fill_keys(array_map(static fn(int $index): string => 'fixed_' . $index, range(1, 27)), 'x');
        $fixedKeys['fixed_1'] = 'key';
        $keyTypes =
            [
                'id' => 'INTEGER',
                'escaped' => 'TEXT',
                'raw_array' => 'INTEGER[]',
                'raw_document' => 'JSONB',
                'raw_bytes' => 'BYTEA',
                'fixed_1' => 'CHAR(3)',
            ] + array_fill_keys(array_keys($fixedKeys), 'TEXT');
        $keyColumns = array_keys($keyTypes);
        $keyList = implode(', ', $keyColumns);
        $definitions = [];
        foreach ($keyTypes as $column => $type) {
            $definitions[] = $column . ' ' . $type;
        }
        $this->connection->executeStatement(
            "CREATE TEMP TABLE {$table} (" . implode(', ', $definitions) . ", status TEXT, PRIMARY KEY ({$keyList}))",
        );
        $rowCount = 2_049; // Thirty-two key columns require more than 65,535 individual bindings.
        $escaped = ['NULL', '', " comma, braces {}, quote \" and apostrophe ', slash \\ and tab\t "];
        $rawArray = '[0:2]={1,NULL,3}';
        $rawDocuments = ['null', '{"key":"a,b","nested":[null]}'];
        $rawBytes = '\\x00017fff';
        $fixedValues = implode(', ', array_fill(0, count($fixedKeys), '?'));
        $this->connection->executeStatement(
            "INSERT INTO {$table} ({$keyList}, status)
                SELECT n, CASE n % 3 WHEN 0 THEN ?::text WHEN 1 THEN ?::text ELSE ?::text END,
                    ?::integer[], CASE WHEN n % 2 = 0 THEN ?::jsonb ELSE ?::jsonb END,
                    ?::bytea, {$fixedValues}, 'pending'
                FROM generate_series(1, ?::integer) AS sequence(n)",
            [...$escaped, $rawArray, ...$rawDocuments, $rawBytes, ...array_values($fixedKeys), $rowCount],
        );
        $owner = ['escaped' => "retired, \"owner\" \\", 'raw_array' => '[1:2]={7,8}'];
        $scopeRow = [...$owner, 'raw_document' => 'null', 'raw_bytes' => $rawBytes, ...$fixedKeys];
        $this->connection->insert($table, ['id' => $rowCount + 1, ...$scopeRow, 'status' => 'delete']);
        $this->connection->insert($table, [
            'id' => $rowCount + 2,
            ...$scopeRow,
            'raw_array' => '[0:1]={7,8}',
            'status' => 'untouched',
        ]);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new MappedRowSetDefinition(
                $table,
                [...$keyColumns, 'status'],
                $keyColumns,
                codecs: ['id' => new IntegerCodec()],
                ownerColumns: ['escaped', 'raw_array'],
            ),
        )();
        $unit = new MappedTableUnitOfWork([$table => $rows], $adapter);
        for ($id = 1; $id <= $rowCount; ++$id) {
            $rows->withKey([
                'id' => $id,
                'escaped' => $escaped[$id % count($escaped)],
                'raw_array' => $rawArray,
                'raw_document' => $rawDocuments[$id % count($rawDocuments)],
                'raw_bytes' => $rawBytes,
                ...$fixedKeys,
            ])->expectColumnValue('status', 'pending')->setColumn('status', 'done');
        }
        $rows->reconcileForOwner($owner, []);
        $this->trace->clear();

        $this->connection->transactional($unit->flush(...));

        $locks = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => str_contains($entry->sql ?? '', 'FOR UPDATE OF mapped_target'),
        ));
        static::assertCount(1, $locks);
        static::assertStringContainsString('unnest(', strtolower($locks[0]->sql ?? ''));
        static::assertCount(count($keyColumns) + count($owner), $locks[0]->parameters);
        $catalogReads = array_filter($this->trace->entries(), static fn(SqlTraceEntry $entry): bool => str_contains(
            $entry->sql ?? '',
            'FROM pg_catalog.pg_attribute',
        ));
        static::assertCount(1, $catalogReads);
        static::assertSame(
            ['done' => $rowCount, 'untouched' => 1],
            array_map(
                intval(...),
                $this->connection->fetchAllKeyValue(
                    "SELECT status, count(*) FROM {$table} GROUP BY status ORDER BY status",
                ),
            ),
        );
    }

    public function test_batch_reads_and_observation_checks_each_use_one_query_with_canonicalized_keys(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE observed_uuids (id UUID PRIMARY KEY, status TEXT)');
        $first = 'AAAA0000-0000-0000-0000-000000000001';
        $second = 'BBBB0000-0000-0000-0000-000000000002';
        $this->connection->insert('observed_uuids', ['id' => $first, 'status' => 'first']);
        $this->connection->insert('observed_uuids', ['id' => $second, 'status' => 'second']);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $schema = new SchemaDefinition([
            new TableDefinition(
                'observed_uuids',
                columns: [
                    new ColumnDefinition('id', type: SqlType::fromSql('uuid')),
                    new ColumnDefinition('status', type: ColumnType::Text),
                ],
                primaryKey: ['id'],
            ),
        ]);
        $rows = $adapter->compileRowSet(SchemaRowSet::fromTable($schema, 'observed_uuids'))();
        $unit = new MappedTableUnitOfWork(['observed_uuids' => $rows], $adapter);
        $this->trace->clear();

        static::assertSame([], $rows->getMany([]));
        static::assertSame([], $this->trace->entries());
        static::assertSame(
            [['status' => 'second'], ['status' => 'first'], ['status' => 'second']],
            $rows->getMany([$second, $first, strtolower($second)], ['status']),
        );
        $entries = $this->trace->entries();
        static::assertCount(1, $entries);
        static::assertCount(2, $entries[0]->parameters);
        $this->trace->clear();

        static::assertSame(
            [['status' => 'second'], ['status' => 'first']],
            $rows->observeMany([$second, $first], ['status']),
        );
        $rows->withKey($first)->setColumn('status', 'first');
        $rows->withKey($second)->setColumn('status', 'second');
        $this->connection->transactional($unit->flush(...));

        $entries = $this->trace->entries();
        $sql = array_values(array_filter(array_column($entries, 'sql')));
        static::assertSame('begin', $entries[1]->operation);
        static::assertCount(2, $sql);
        static::assertStringStartsWith('SELECT ', $sql[0]);
        static::assertStringStartsWith('SELECT ', $sql[1]);
        static::assertStringEndsWith('FOR SHARE', $sql[1]);
    }

    public function test_conflict_retains_the_full_plan_but_only_the_executed_prefix_and_rollback(): void
    {
        $inspection = $this->inspect('optimistic-conflict');
        static::assertFalse($inspection->succeeded());
        static::assertInstanceOf(ConcurrencyException::class, $inspection->error);
        static::assertCount(3, $inspection->plan->rowUpdates);
        $entries = $this->scenarioEntries($inspection);
        $statements = array_values(array_filter(
            $entries,
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $statements);
        static::assertStringContainsString('ORDER BY mapped_target."id" FOR UPDATE', $statements[0]->sql);
        static::assertStringContainsString('UPDATE ', $statements[1]->sql);
        static::assertSame(
            ['a', 'active', 'pending', 'b', 'active', 'pending'],
            array_values($statements[1]->parameters),
        );
        // The SQL succeeded with one affected row; the adapter then reported the optimistic conflict.
        static::assertNull($statements[1]->errorClass);
        static::assertSame('rollback', array_last($entries)->operation);
        $this->assertCleanedUp($inspection);
        static::assertStringContainsString(ConcurrencyException::class, TextReport::render($inspection));
    }

    public function test_deletes_with_different_expectations_share_one_statement(): void
    {
        $inspection = new Inspector($this->connection, $this->trace)->run(
            new Scenario(static function (MappedRowSet $rows): void {
                $rows->withKey('a')->expectColumnValue('status', 'pending')->delete();
                $rows->withKey('b')->expectColumnValue('note', null)->delete();
                $rows->withKey('c')->delete();
            }, initialRows: [['id' => 'a', 'status' => 'pending'], ['id' => 'b'], ['id' => 'c']]),
        );

        static::assertTrue($inspection->succeeded());
        $entries = $this->scenarioEntries($inspection);
        $statements = array_values(array_filter(
            $entries,
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $statements);
        static::assertStringContainsString('ORDER BY mapped_target."id" FOR UPDATE', $statements[0]->sql);
        static::assertStringStartsWith('DELETE ', $statements[1]->sql);
        static::assertSame(['a', 'pending', 'b', null, 'c'], array_values($statements[1]->parameters));
    }

    public function test_table_lock_order_is_independent_of_row_set_order(): void
    {
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rowSets = [];
        foreach (['first' => 'z_rows', 'second' => 'a_rows'] as $name => $table) {
            $this->connection->executeStatement(sprintf(
                'CREATE TEMP TABLE %s (id TEXT PRIMARY KEY, status TEXT)',
                $table,
            ));
            $this->connection->insert($table, ['id' => 'row', 'status' => 'pending']);
            $rows = $adapter->compileRowSet(new MappedRowSetDefinition($table, ['id', 'status'], ['id']))();
            $rows->withKey('row')->setColumn('status', 'done');
            $rowSets[$name] = $rows;
        }
        $unit = new MappedTableUnitOfWork($rowSets, $adapter);
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(4, $sql);
        static::assertStringContainsString('FROM "a_rows" AS mapped_target', $sql[0]);
        static::assertStringContainsString('FROM "z_rows" AS mapped_target', $sql[1]);
        static::assertStringStartsWith('UPDATE "z_rows"', $sql[2]);
        static::assertStringStartsWith('UPDATE "a_rows"', $sql[3]);
    }

    public function test_work_failure_preserves_pending_changes_and_a_later_run_starts_clean(): void
    {
        $error = new \RuntimeException('Decision failed.');
        $inspector = new Inspector($this->connection, $this->trace);
        $inspection = $inspector->run(new Scenario(static function (MappedRowSet $rows) use ($error): void {
            $rows->withKey('a')->insert()->setColumn('status', 'pending');
            throw $error;
        }));
        static::assertSame($error, $inspection->error);
        static::assertCount(1, $inspection->plan->rowUpdates);
        static::assertSame([], $this->scenarioEntries($inspection));
        $this->assertCleanedUp($inspection);
        $next = $inspector->run(new Scenario(static function (MappedRowSet $rows): void {
            $rows->withKey('next')->insert()->setColumn('status', 'active');
        }));
        static::assertTrue($next->succeeded());
        static::assertSame('next', $next->plan->rowUpdates[0]->key->value('id'));
        foreach ($next->entries as $entry) {
            static::assertStringNotContainsString($inspection->tableName, $entry->sql ?? '');
        }
        $this->assertCleanedUp($next);
    }

    public function test_setup_failure_is_reported_and_the_created_table_is_cleaned_up(): void
    {
        $error = new \RuntimeException('Preparation failed.');
        $inspection = new Inspector($this->connection, $this->trace)->run(
            new Scenario(static function (): void {}, prepare: static function () use ($error): void {
                throw $error;
            }),
        );
        static::assertSame($error, $inspection->error);
        static::assertNull($inspection->plan);
        static::assertStringContainsString('setup failed', TextReport::render($inspection));
        $this->assertCleanedUp($inspection);
    }

    public function test_a_scenario_can_declare_a_column_added_during_setup(): void
    {
        $inspection = new Inspector($this->connection, $this->trace)->run(new Scenario(
            static function (MappedRowSet $rows): void {
                $row = $rows->withKey('a');
                static::assertSame(['attempts' => 0], $row->observe(['attempts']));
                $row->setColumn('attempts', 1);
            },
            initialRows: [['id' => 'a']],
            prepare: static function (Connection $connection, string $table): void {
                $connection->executeStatement(
                    'ALTER TABLE '
                    . $connection->quoteSingleIdentifier($table)
                    . ' ADD COLUMN attempts INTEGER NOT NULL DEFAULT 0',
                );
            },
            extraColumns: [new ColumnDefinition('attempts', type: ColumnType::Int32)],
        ));

        static::assertTrue($inspection->succeeded());
        static::assertSame(['attempts' => 1], $inspection->plan->rowUpdates[0]->setColumns);
        $this->assertCleanedUp($inspection);
    }

    /** @return iterable<string, array{string, int}> */
    public static function commandScenarios(): iterable
    {
        yield 'built-in success' => ['batch-writes', 0];
        yield 'PHP file' => [dirname(__DIR__, 4) . '/examples/mapped-table-sql/scenarios/check-only.php', 0];
        yield 'conflict' => ['optimistic-conflict', 1];
    }

    #[Group('slow')]
    #[DataProvider('commandScenarios')]
    public function test_command_prints_a_redirectable_report_and_preserves_the_exit_status(
        string $scenario,
        int $status,
    ): void {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 4) . '/examples/mapped-table-sql/bin/inspect.php',
            $scenario,
            '--dsn=' . $this->dsn,
            '--no-ansi',
        ]);
        $process->run();
        static::assertSame($status, $process->getExitCode(), $process->getErrorOutput());
        $output = $process->getOutput();
        static::assertStringContainsString('Pending plan', $output);
        static::assertStringContainsString('Parameters:', $output);
        static::assertStringContainsString('[cleanup]', $output);
        static::assertStringContainsString('Result: ' . (0 === $status ? 'OK' : 'FAILED'), $output);
        static::assertStringNotContainsString("\033[", $output);
    }

    private function inspect(string $name): Inspection
    {
        $scenario = require dirname(__DIR__, 4) . '/examples/mapped-table-sql/scenarios/' . $name . '.php';
        return new Inspector($this->connection, $this->trace)->run($scenario);
    }

    /** @return list<SqlTraceEntry> */
    private function scenarioEntries(Inspection $inspection): array
    {
        return array_values(array_filter(
            $inspection->entries,
            static fn(SqlTraceEntry $entry): bool => 'scenario' === $entry->phase,
        ));
    }

    private function assertCleanedUp(Inspection $inspection): void
    {
        static::assertNull($inspection->cleanupError);
        static::assertFalse($this->connection->isTransactionActive());
        static::assertNull($this->connection->fetchOne('SELECT to_regclass(?)::text', [
            'pg_temp.' . $inspection->tableName,
        ]));
    }
}
