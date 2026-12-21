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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\RowMapping;
use Ultra\MappedTable\Tests\Support\FlushSqlSnapshot;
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

    public function test_scoped_reads_and_upserts_keep_one_statement_per_batch_with_the_physical_conflict_key(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE scoped_products (id TEXT PRIMARY KEY, tenant TEXT NOT NULL, region INT NOT NULL, name TEXT)',
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'scoped_products',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('tenant', type: 'text'),
                    new ColumnDefinition('region', type: 'integer'),
                    new ColumnDefinition('name', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(scope: ['tenant', 'region'])],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['products' => $rows], $adapter);
        $scope = ['tenant' => 'a', 'region' => 1];
        $this->trace->clear();
        foreach (['x', 'y'] as $id) {
            $rows->withKey($id, $scope)->upsert()->setColumn('name', $id);
        }
        $this->connection->transactional($unit->flush(...));
        static::assertSame([['name' => 'x'], ['name' => 'y'], null], $rows->getMany(['x', 'y', 'z'], ['name'], $scope));
        static::assertNull($rows->withKey('x', ['tenant' => 'a', 'region' => 2])->get());
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(3, $sql);
        static::assertStringContainsString('ON CONFLICT ("id") DO UPDATE', $sql[0]);
        static::assertStringContainsString('mapped_target."tenant" = EXCLUDED."tenant"', $sql[0]);
        static::assertStringContainsString('mapped_target."region" = EXCLUDED."region"', $sql[0]);
        static::assertStringContainsString('WHERE mapped_target."region" = ? AND mapped_target."tenant" = ?', $sql[1]);
        static::assertStringContainsString('WHERE "id" = ? AND "region" = ? AND "tenant" = ?', $sql[2]);

        $this->trace->clear();
        static::assertSame([['name' => 'y'], null, ['name' => 'y']], $rows->getMany(['y', 'z', 'y'], ['name'], $scope));
        static::assertCount(1, $this->trace->entries());
        static::assertStringContainsString('"id" = ANY(?::text[])', $this->trace->entries()[0]->sql);
        static::assertSame([1, 'a', '{"y","z"}'], array_values($this->trace->entries()[0]->parameters));

        $this->trace->clear();
        static::assertSame(
            [['name' => 'x'], ['name' => 'y'], null, null],
            $rows->getMany([
                ['id' => 'x'] + $scope,
                ['id' => 'y'] + $scope,
                ['id' => 'x', 'region' => 2, 'tenant' => 'a'],
                ['id' => 'y', 'region' => 1, 'tenant' => 'b'],
            ], ['name']),
        );
        static::assertCount(1, $this->trace->entries());
        static::assertStringContainsString('JOIN (VALUES', $this->trace->entries()[0]->sql);
        static::assertCount(12, $this->trace->entries()[0]->parameters);
    }

    #[TestWith([false], 'default')]
    #[TestWith([true], 'single writer')]
    public function test_single_writer_flush_skips_lock_ordering_and_observation_locks(bool $singleWriter): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE single_writer_rows (id TEXT PRIMARY KEY, status TEXT)');
        $this->connection->insert('single_writer_rows', ['id' => 'present', 'status' => 'ready']);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'single_writer_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(singleWriter: $singleWriter, protectAbsentKeys: true)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['single_writer_rows' => $rows], $adapter);

        $rows->expectSameRowKeys(['present']);
        $rows->withKey('present')->expectColumnValue('status', 'ready');
        $rows->withKey('absent')->expectAbsent();
        $rows->withKey('b')->upsert()->setColumn('status', 'second');
        $rows->withKey('a')->upsert()->setColumn('status', 'first');
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        $sql = implode("\n", array_column($queries, 'sql'));
        if ($singleWriter) {
            static::assertCount(4, $queries);
            static::assertStringNotContainsString('pg_advisory_xact_lock', $sql);
            static::assertStringNotContainsString('FOR SHARE', $sql);
            static::assertStringNotContainsString('ORDER BY', $sql);
        } else {
            static::assertCount(6, $queries);
            static::assertStringContainsString('pg_advisory_xact_lock', $sql);
            static::assertStringContainsString('FOR SHARE', $sql);
            static::assertStringContainsString('ORDER BY "id"', $sql);
        }
        $upsert = array_last($queries);
        static::assertStringStartsWith('INSERT', $upsert->sql);
        static::assertSame(
            $singleWriter ? ['b', 'second', 'a', 'first'] : ['a', 'first', 'b', 'second'],
            array_values($upsert->parameters),
        );
        static::assertSame(
            ['a' => 'first', 'b' => 'second', 'present' => 'ready'],
            $this->connection->fetchAllKeyValue('SELECT id, status FROM single_writer_rows ORDER BY id'),
        );
        static::assertFalse($unit->hasPendingChanges());
    }

    #[TestWith([false, 8], 'default')]
    #[TestWith([true, 4], 'single writer')]
    public function test_single_writer_batches_interleaved_writes_by_their_columns(
        bool $singleWriter,
        int $statementCount,
    ): void {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE batched_rows (id TEXT PRIMARY KEY, status TEXT, note TEXT, units INT NOT NULL DEFAULT 0)',
        );
        $this->connection->executeStatement(
            "INSERT INTO batched_rows VALUES ('a', 'old', NULL, 0),
            ('c', 'old', NULL, 10), ('e', 'old', 'before', 0), ('h', 'old', 'before', 0)",
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'batched_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('note', type: 'text', nullable: true),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(singleWriter: $singleWriter)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['batched_rows' => $rows], $adapter);

        $rows
            ->withKey('a')
            ->expectColumnValues(['status' => 'old', 'note' => null])
            ->setColumns([
                'status' => 'updated-a',
                'note' => 'note-a',
            ]);
        $rows->withKey('b')->insert()->setColumns(['status' => 'inserted-b', 'note' => 'note-b']);
        $rows->withKey('c')->upsert()->incrementColumn('units', -2);
        $rows->withKey('d')->upsert()->setColumns(['status' => 'upserted-d', 'note' => 'note-d']);
        $rows
            ->withKey('e')
            ->expectColumnValues(['note' => 'before', 'status' => 'old'])
            ->setColumns([
                'note' => null,
                'status' => 'updated-e',
            ]);
        $rows->withKey('f')->insert()->setColumns(['note' => 'note-f', 'status' => 'inserted-f']);
        $rows->withKey('g')->upsert()->incrementColumn('units', 3);
        $rows->withKey('h')->upsert()->setColumns(['note' => null, 'status' => 'upserted-h']);

        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_filter(array_column($this->trace->entries(), 'sql'));
        static::assertCount($statementCount, $sql);
        static::assertSame(
            [
                ['a', 'updated-a',  'note-a', 0],
                ['b', 'inserted-b', 'note-b', 0],
                ['c', 'old',        null,     8],
                ['d', 'upserted-d', 'note-d', 0],
                ['e', 'updated-e',  null,     0],
                ['f', 'inserted-f', 'note-f', 0],
                ['g', null,         null,     3],
                ['h', 'upserted-h', null,     0],
            ],
            $this->connection->fetchAllNumeric('SELECT id, status, note, units FROM batched_rows ORDER BY id'),
        );
    }

    public function test_plain_inserts_and_upserts_keep_their_own_batches_and_defaults(): void
    {
        $this->connection->executeStatement(
            "CREATE TEMP TABLE plain_records (id TEXT PRIMARY KEY, status TEXT DEFAULT 'draft', note TEXT DEFAULT 'generated')",
        );
        $this->connection->executeStatement("INSERT INTO plain_records VALUES ('c', 'previous', 'keep')");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'plain_records',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true, defaultExpression: "'draft'"),
                    new ColumnDefinition('note', type: 'text', nullable: true, defaultExpression: "'generated'"),
                ],
                primaryKey: ['id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['plain_records' => $rows], $adapter);
        $rows->withKey('a')->insert()->setColumn('status', 'ready');
        $rows->withKey('b')->insert()->setColumn('note', null);
        $rows->withKey('c')->upsert()->setColumn('status', 'published');
        $rows->withKey('d')->upsert()->setColumn('status', 'ready');

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        static::assertSame(
            [
                ['a', 'ready',     'generated'],
                ['b', 'draft',     null],
                ['c', 'published', 'keep'],
                ['d', 'ready',     'generated'],
            ],
            $this->connection->fetchAllNumeric('SELECT id, status, note FROM plain_records ORDER BY id'),
        );
        $this->assertFlushSnapshot('plain-inserts-and-upserts');
    }

    public function test_plain_updates_increments_and_deletes_keep_their_own_batches(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE plain_stock (id TEXT PRIMARY KEY, status TEXT, units INT NOT NULL)',
        );
        $this->connection->executeStatement("INSERT INTO plain_stock VALUES
            ('a', 'draft', 10), ('b', 'draft', 20), ('c', 'draft', 30),
            ('d', 'draft', 40), ('e', 'draft', 50), ('f', 'draft', 60)");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'plain_stock',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['plain_stock' => $rows], $adapter);
        $rows->withKey('a')->setColumn('status', 'ready');
        $rows->withKey('b')->setColumn('status', 'archived');
        $rows->withKey('c')->incrementColumn('units', 2);
        $rows->withKey('d')->incrementColumn('units', -3);
        $rows->withKey('e')->delete();
        $rows->withKey('f')->delete();

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        static::assertSame(
            [['a', 'ready', 10], ['b', 'archived', 20], ['c', 'draft', 32], ['d', 'draft', 37]],
            $this->connection->fetchAllNumeric('SELECT id, status, units FROM plain_stock ORDER BY id'),
        );
        $this->assertFlushSnapshot('plain-updates-increments-and-deletes');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_list_writes_and_creation_conditions_flush_without_reading_rows(bool $singleWriter): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE lists (id TEXT PRIMARY KEY, payload JSONB, status TEXT)',
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'lists',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('payload', type: 'jsonb', nullable: true),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(singleWriter: $singleWriter)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['lists' => $rows], $adapter);
        $this->trace->clear();
        foreach (['a', 'b'] as $id) {
            $rows->withKey($id)->appendJsonValue('payload', $id)->insertIfAbsent();
        }
        $rows
            ->withKey('c')
            ->addJsonValueIfAbsent('payload', 'c')
            ->upsert()
            ->setColumn('status', 'ready', when: RowCondition::equals('payload', ['c']));
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertStringContainsString('ON CONFLICT ("id") DO NOTHING', $sql[0]);
        static::assertStringContainsString('ON CONFLICT ("id") DO UPDATE', $sql[1]);
        static::assertSame(['status' => 'ready'], $rows->withKey('c')->get(['status']));
    }

    #[TestWith([null, 2, 'json-key-increment'], 'stored counter')]
    #[TestWith([4, 5, 'json-object-merge-and-key-increment'], 'counter supplied by merge')]
    public function test_json_key_increment_flushes_as_one_update(
        ?int $mergedAttempts,
        int $expectedAttempts,
        string $snapshot,
    ): void {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE documents (id TEXT PRIMARY KEY, payload JSONB NOT NULL)',
        );
        $this->connection->insert('documents', ['id' => 'doc', 'payload' => '{"source":"import","attempts":1}']);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'documents',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('payload', type: 'jsonb'),
                ],
                primaryKey: ['id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
        $row = $rows->withKey('doc');
        if (null !== $mergedAttempts) {
            $row->mergeJsonObject('payload', ['attempts' => $mergedAttempts]);
        }
        $row->incrementJsonKey('payload', 'attempts', 1);

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        static::assertJsonStringEqualsJsonString(
            sprintf('{"source":"import","attempts":%d}', $expectedAttempts),
            $this->connection->fetchOne("SELECT payload FROM documents WHERE id = 'doc'"),
        );
        $this->assertFlushSnapshot($snapshot);
    }

    public function test_plain_updates_bind_composite_keys_and_nullable_jsonb_with_their_declared_types(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE documents (tenant UUID, id INTEGER, payload JSONB, PRIMARY KEY (tenant, id))',
        );
        $tenant = '12345678-9abc-4def-8123-456789abcdef';
        $this->connection->executeStatement('INSERT INTO documents VALUES (?, 1, NULL), (?, 2, \'{}\')', [
            $tenant,
            $tenant,
        ]);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'documents',
                columns: [
                    new ColumnDefinition('tenant', type: 'uuid'),
                    new ColumnDefinition('id', type: 'integer'),
                    new ColumnDefinition('payload', type: 'jsonb', nullable: true),
                ],
                primaryKey: ['tenant', 'id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
        $rows->withKey(['tenant' => $tenant, 'id' => 1])->setColumn('payload', ['status' => 'ready']);
        $rows->withKey(['tenant' => $tenant, 'id' => 2])->setColumn('payload', null);

        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringContainsString('VALUES (?::integer, ?::uuid, ?::jsonb)', $sql[0]);
        static::assertSame(
            [
                ['{"status": "ready"}'],
                [null],
            ],
            $this->connection->fetchAllNumeric('SELECT payload FROM documents ORDER BY id'),
        );

        $rows->withKey(['tenant' => $tenant, 'id' => 1])->setColumn('payload', null);
        $rows->withKey(['tenant' => $tenant, 'id' => 3])->setColumn('payload', ['status' => 'missing']);
        try {
            $this->connection->transactional($unit->flush(...));
            static::fail('Expected the missing row to abort the flush.');
        } catch (ConcurrencyException) {
            static::assertSame(
                '{"status": "ready"}',
                $this->connection->fetchOne('SELECT payload FROM documents WHERE id = 1'),
            );
        }
    }

    #[TestWith([false, [['a', 'b'], ['c', 'd'], ['e', 'f'], ['g']]], 'default')]
    #[TestWith([true, [['a', 'b', 'e', 'f'], ['c', 'd'], ['g']]], 'single writer')]
    public function test_conditional_updates_batch_by_expression_shape_and_keep_the_mode_order(
        bool $singleWriter,
        array $expectedBatches,
    ): void {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE conditional_rows (id TEXT PRIMARY KEY, status TEXT, units INT NOT NULL)',
        );
        $this->connection->executeStatement(
            "INSERT INTO conditional_rows VALUES
            ('a', 'draft', 2), ('b', 'hold', 3), ('c', 'plain', 10),
            ('d', 'plain', 20), ('e', 'draft', 1), ('f', 'queue', 5), ('g', 'draft', 3)",
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'conditional_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(singleWriter: $singleWriter)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['conditional_rows' => $rows], $adapter);
        $conditional = static function (
            string $id,
            string $status,
            int $delta,
            RowCondition $threshold,
            int $result,
        ) use ($rows): void {
            $rows
                ->withKey($id)
                ->incrementColumn('units', $delta, when: RowCondition::equals('status', $status))
                ->incrementColumn('units', 1, when: $threshold)
                ->expectColumnValue('units', $result)
                ->setColumn('status', 'done');
        };
        $conditional('a', 'draft', 2, RowCondition::atLeast('units', 4), 5);
        $conditional('b', 'draft', 7, RowCondition::atLeast('units', 3), 4);
        $rows->withKey('c')->incrementColumn('units', 2);
        $rows->withKey('d')->incrementColumn('units', -2);
        $conditional('e', 'draft', 3, RowCondition::atLeast('units', 9), 4);
        $conditional('f', 'queue', 1, RowCondition::atLeast('units', 6), 7);
        $conditional('g', 'draft', 1, RowCondition::equals('units', 5), 4);

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        $keys = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        $statements = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => 'flush' === $entry->phase && null !== $entry->sql,
        ));
        static::assertSame($expectedBatches, array_map(
            static fn(SqlTraceEntry $entry): array => array_values(array_intersect($entry->parameters, $keys)),
            $statements,
        ));
        static::assertSame(
            [
                ['a', 'done', 5],
                ['b', 'done', 4],
                ['c', 'plain', 12],
                ['d', 'plain', 18],
                ['e', 'done', 4],
                ['f', 'done', 7],
                ['g', 'done', 4],
            ],
            $this->connection->fetchAllNumeric('SELECT id, status, units FROM conditional_rows ORDER BY id'),
        );
        $this->assertFlushSnapshot($singleWriter ? 'conditional-updates.single-writer' : 'conditional-updates.default');
    }

    public function test_optimistic_conflict_rolls_back_an_earlier_statement_and_stops_the_flush(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE conflicting_rows (id TEXT PRIMARY KEY, status TEXT, note TEXT)',
        );
        $this->connection->executeStatement(
            "INSERT INTO conflicting_rows VALUES ('a', 'draft', NULL), ('b', 'changed', NULL), ('c', 'draft', NULL)",
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'conflicting_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('note', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['conflicting_rows' => $rows], $adapter);
        $rows->withKey('a')->setColumn('status', 'done');
        $rows->withKey('b')->expectColumnValue('status', 'draft')->setColumn('status', 'done');
        $rows->withKey('c')->setColumn('note', 'next statement');

        try {
            $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));
            static::fail('Expected the stale write to abort the flush.');
        } catch (ConcurrencyException) {
            static::assertSame(
                [
                    ['a', 'draft',   null],
                    ['b', 'changed', null],
                    ['c', 'draft',   null],
                ],
                $this->connection->fetchAllNumeric('SELECT id, status, note FROM conflicting_rows ORDER BY id'),
            );
        }

        $this->assertFlushSnapshot('optimistic-conflict.rollback');
    }

    public function test_single_writer_batches_conditional_deletes_and_replacements_with_rollback(): void
    {
        $this->connection->executeStatement(
            "CREATE TEMP TABLE replaced_rows (id TEXT PRIMARY KEY, status TEXT, note TEXT DEFAULT 'default')",
        );
        $this->connection->executeStatement(
            "INSERT INTO replaced_rows VALUES
            ('a', 'old', NULL), ('b', 'old', 'note'), ('c', 'old', NULL), ('d', 'old', 'note')",
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'replaced_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('note', type: 'text', nullable: true, defaultExpression: "'default'"),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(singleWriter: true)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['replaced_rows' => $rows], $adapter);
        $buffer = static function (string $expectedNote) use ($rows): void {
            $rows->withKey('a')->expectColumnValue('status', 'old')->delete();
            $rows->withKey('b')->expectColumnValue('note', 'note')->delete();
            $rows->withKey('c')->expectColumnValue('status', 'old')->delete()->insert()->setColumn('status', 'new-c');
            $rows
                ->withKey('d')
                ->expectColumnValue('note', $expectedNote)
                ->delete()
                ->insert()
                ->setColumn('status', 'new-d');
        };

        $buffer('incorrect');
        try {
            $this->connection->transactional($unit->flush(...));
            static::fail('Expected the replacement batch to enforce the individual condition.');
        } catch (ConcurrencyException) {
            static::assertSame(
                ['a', 'b', 'c', 'd'],
                $this->connection->fetchFirstColumn('SELECT id FROM replaced_rows ORDER BY id'),
            );
        }
        $unit->clear();
        $buffer('note');
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(3, $sql);
        static::assertStringStartsWith('DELETE', $sql[0]);
        static::assertStringStartsWith('DELETE', $sql[1]);
        static::assertStringStartsWith('INSERT', $sql[2]);
        static::assertSame(
            [
                ['c', 'new-c', 'default'],
                ['d', 'new-d', 'default'],
            ],
            $this->connection->fetchAllNumeric('SELECT id, status, note FROM replaced_rows ORDER BY id'),
        );
    }

    public function test_single_writer_checks_and_reconciles_multiple_owners_in_batches(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE reconciled_rows (owner TEXT, id TEXT, PRIMARY KEY (owner, id))',
        );
        $this->connection->executeStatement(
            "INSERT INTO reconciled_rows VALUES
            ('a', 'keep'), ('a', 'remove'), ('b', 'remove'), ('c', 'keep')",
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'reconciled_rows',
                columns: [
                    new ColumnDefinition('owner', type: 'text'),
                    new ColumnDefinition('id', type: 'text'),
                ],
                primaryKey: ['owner', 'id'],
                attributes: [new RowMapping(ownerColumns: ['owner'], singleWriter: true)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['reconciled_rows' => $rows], $adapter);
        $rows->expectSameRowKeysForOwner(['owner' => 'a'], [
            ['owner' => 'a', 'id' => 'keep'],
            ['owner' => 'a', 'id' => 'remove'],
        ]);
        $rows->expectSameRowKeysForOwner(['owner' => 'b'], [['owner' => 'b', 'id' => 'remove']]);
        $rows->reconcileForOwner(['owner' => 'a'], [new MappedRow(['owner' => 'a', 'id' => 'keep'], [])]);
        $rows->reconcileForOwner(['owner' => 'b'], []);
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(3, $sql);
        static::assertStringStartsWith('SELECT requested.position', $sql[0]);
        static::assertStringStartsWith('DELETE', $sql[1]);
        static::assertStringStartsWith('INSERT', $sql[2]);
        static::assertSame(
            [['a', 'keep'], ['c', 'keep']],
            $this->connection->fetchAllNumeric('SELECT owner, id FROM reconciled_rows ORDER BY owner, id'),
        );
    }

    public function test_increment_writes_batch_by_shape_without_reading_rows(): void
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
        $rows = $adapter->compileRowSet($schema->table('stock'))();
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
        static::assertCount(2, $sql);
        static::assertStringStartsWith('INSERT', $sql[0]);
        static::assertStringContainsString('VALUES (?, ?, ?), (?, ?, ?)', $sql[0]);
        static::assertStringStartsWith('UPDATE', $sql[1]);
        static::assertStringContainsString('VALUES (?::text, ?::text[], ?::bigint, ?::jsonb)', $sql[1]);
        static::assertSame(
            [
                ['id' => 'a', 'units' => 17, 'event_count' => 2, 'tags' => null],
                ['id' => 'b', 'units' => 2, 'event_count' => 1, 'tags' => null],
                ['id' => 'c', 'units' => 33, 'event_count' => 2, 'tags' => '{one}'],
                ['id' => 'd', 'units' => 36, 'event_count' => 3, 'tags' => '{two,three}'],
            ],
            $this->connection->fetchAllAssociative('SELECT id, units, event_count, tags FROM stock ORDER BY id'),
        );

        $this->trace->clear();
        $rows->withKey('c')->updateIfPresent()->incrementColumn('units', 1);
        $rows->withKey('missing-update')->updateIfPresent()->incrementColumn('units', 1);
        $rows->withKey('b')->deleteIfPresent();
        $rows->withKey('missing-delete')->deleteIfPresent();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertStringStartsWith('DELETE', $sql[0]);
        static::assertStringStartsWith('UPDATE', $sql[1]);
        static::assertStringContainsString('VALUES (?::text, ?::bigint), (?::text, ?::bigint)', $sql[1]);
    }

    public function test_batched_conditions_preserve_domain_and_timestamp_comparisons(): void
    {
        $this->connection->executeStatement('CREATE DOMAIN pg_temp."Positive level" AS smallint CHECK (VALUE > 0)');
        $this->connection->executeStatement('CREATE TEMP TABLE conditional_types (
                id TEXT PRIMARY KEY, status TEXT, level pg_temp."Positive level", recorded TIMESTAMP(3)
            )');
        $this->connection->executeStatement("INSERT INTO conditional_types VALUES
                ('a', 'draft', 1, '2026-01-01 12:00:00.123'),
                ('b', 'draft', 2, '2026-01-01 12:00:00.123')");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'conditional_types',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                    new ColumnDefinition('level', type: 'pg_temp."Positive level"', nullable: true),
                    new ColumnDefinition('recorded', type: SqlType::timestamp(3), nullable: true),
                ],
                primaryKey: ['id'],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['conditional_types' => $rows], $adapter);
        $rows
            ->withKey('a')
            ->setColumn('status', 'approved', when: RowCondition::equals('level', 1))
            ->setColumn('status', 'exact', when: RowCondition::equals('recorded', '2026-01-01 12:00:00.1234'));
        $rows
            ->withKey('b')
            ->setColumn('status', 'approved', when: RowCondition::equals('level', -1))
            ->setColumn('status', 'exact', when: RowCondition::equals('recorded', '2026-01-01 12:00:00.1234'));
        $this->trace->clear();

        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringContainsString('COALESCE((NULL::"conditional_types")."level", ?)', $sql[0]);
        static::assertStringContainsString('?::timestamp', $sql[0]);
        static::assertStringNotContainsString('incoming.active', $sql[0]);
        static::assertSame(
            ['a' => 'approved', 'b' => 'draft'],
            $this->connection->fetchAllKeyValue('SELECT id, status FROM conditional_types ORDER BY id'),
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
        $rows = $this->ownerReadRows();
        $rows->rowsForOwner(['owner_id' => 'order'], []);

        $entries = $this->trace->entries();
        static::assertCount(1, $entries);
        static::assertStringStartsWith('SELECT "id", "owner_id" FROM', $entries[0]->sql);
    }

    public function test_reconciled_owner_reads_skip_sql_for_known_projections(): void
    {
        $rows = $this->ownerReadRows();
        $owner = ['owner_id' => 'order'];
        $line = new MappedRow([...$owner, 'id' => 'line'], []);
        $rows->reconcileForOwner($owner, [$line]);
        $rows->withKey(['owner_id' => 'other', 'id' => 'line'])->updateIfPresent()->setColumn('status', 'other');

        $rows->withKey([...$owner, 'id' => 'missing'])->updateIfPresent()->setColumn('status', 'ignored');
        static::assertEquals([$line], $rows->rowsForOwner($owner, []));
        static::assertEquals([$line->key], $rows->observeKeysForOwner($owner));
        $rows->withKey($line->key)->setColumn('status', null);
        static::assertSame(
            ['id' => 'line', 'status' => null],
            $rows->rowsForOwner($owner, ['id', 'status'])[0]->columns,
        );
        static::assertSame(['status' => null], $rows->rowsForOwner($owner)[0]->columns);

        $rows->withKey($line->key)->delete();
        $added = new MappedRow([...$owner, 'id' => 'added'], ['status' => 'new']);
        $rows->withKey($added->key)->insert()->setColumns($added->columns);
        static::assertEquals([$added], $rows->rowsForOwner($owner));
        $rows->reconcileForOwner($owner, []);
        static::assertSame([], $rows->rowsForOwner($owner));
        static::assertSame([], $this->trace->entries());
    }

    public function test_reconciled_owner_reads_storage_for_unknown_values(): void
    {
        $rows = $this->ownerReadRows();
        $owner = ['owner_id' => 'order'];
        $line = new MappedRow([...$owner, 'id' => 'line'], ['status' => 'stored']);
        $this->connection->insert('owner_read_rows', $line->key->values + $line->columns);
        $this->trace->clear();

        $rows->reconcileForOwner($owner, [new MappedRow($line->key, [])]);
        static::assertEquals([$line], $rows->rowsForOwner($owner));
        static::assertCount(1, $this->trace->entries());
        $rows->withKey($line->key)->setColumn('status', 'changed');
        static::assertSame(['status' => 'changed'], $rows->rowsForOwner($owner)[0]->columns);
        static::assertCount(1, $this->trace->entries());
    }

    private function ownerReadRows(): MappedRowSet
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
                attributes: [new RowMapping(ownerColumns: ['owner_id'])],
            ),
        ]);
        $rows = $adapter->compileRowSet($schema->table('owner_read_rows'))();
        $this->trace->clear();

        return $rows;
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
            new TableDefinition(
                $table,
                columns: [
                    new ColumnDefinition('tenant', type: 'text'),
                    new ColumnDefinition('owner_id', type: 'integer'),
                    new ColumnDefinition('id', type: 'text'),
                ],
                primaryKey: ['tenant', 'owner_id', 'id'],
                attributes: [new RowMapping(ownerColumns: ['tenant', 'owner_id'])],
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
        $rows = $adapter->compileRowSet($schema->table('observed_uuids'))();
        $unit = new MappedTableUnitOfWork(['observed_uuids' => $rows], $adapter);
        $this->trace->clear();

        static::assertSame(
            [['status' => 'first'], ['status' => 'first']],
            $rows->getMany([$first, strtolower($first)], ['status']),
        );
        static::assertCount(1, $this->trace->entries());
        static::assertStringContainsString('WHERE "id" = ?', $this->trace->entries()[0]->sql);
        $this->trace->clear();

        static::assertSame([], $rows->getMany([]));
        static::assertSame([], $this->trace->entries());
        static::assertSame(
            [['status' => 'second'], ['status' => 'first'], ['status' => 'second']],
            $rows->getMany([$second, $first, strtolower($second)], ['status']),
        );
        $entries = $this->trace->entries();
        static::assertCount(1, $entries);
        static::assertCount(1, $entries[0]->parameters);
        static::assertStringContainsString('"id" = ANY(?::uuid[])', $entries[0]->sql);
        $this->trace->clear();

        $missing = 'cccc0000-0000-0000-0000-000000000003';
        static::assertSame(
            [['status' => 'second'], null, ['status' => 'first']],
            $rows->getMany([$second, $missing, $first], ['status']),
        );
        static::assertCount(1, $this->trace->entries());
        static::assertSame($entries[0]->sql, $this->trace->entries()[0]->sql);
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
        static::assertCount(1, $statements);
        static::assertStringContainsString('UPDATE ', $statements[0]->sql);
        static::assertSame(
            ['a', 'active', 'pending', 'b', 'active', 'pending'],
            array_values($statements[0]->parameters),
        );
        // The SQL succeeded with one affected row; the adapter then reported the optimistic conflict.
        static::assertNull($statements[0]->errorClass);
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
        static::assertCount(1, $statements);
        static::assertStringStartsWith('DELETE ', $statements[0]->sql);
        static::assertSame(['a', 'pending', 'b', null, 'c'], array_values($statements[0]->parameters));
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

    private function assertFlushSnapshot(string $name): void
    {
        $file = __DIR__ . '/Snapshots/' . $name . '.sql.txt';
        $actual = FlushSqlSnapshot::render($this->trace->entries());
        if ('1' === getenv('UPDATE_MAPPED_TABLE_SQL_SNAPSHOTS')) {
            static::assertSame(strlen($actual), file_put_contents($file, $actual, LOCK_EX), 'Could not write ' . $file);
        }

        static::assertStringEqualsFile($file, $actual);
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
