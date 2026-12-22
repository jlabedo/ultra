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
use Ultra\MappedTable\AppendJsonValue;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\IncrementJsonKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\FlushSqlSnapshot;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyAction;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\IndexDefinition;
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
            static::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to inspect OptimisticRowSet SQL.');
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
                attributes: [new OptimisticRowMapping(scope: ['tenant', 'region'])],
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

    public function test_batched_upserts_share_a_statement_without_sorting_keys_or_taking_observation_locks(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE batched_rows (id TEXT PRIMARY KEY, status TEXT)');
        $this->connection->insert('batched_rows', ['id' => 'present', 'status' => 'ready']);
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'batched_rows',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('status', type: 'text', nullable: true),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['batched_rows' => $rows], $adapter);

        $rows->withKey('b')->upsert(['status' => 'second']);
        $rows->withKey('a')->upsert(['status' => 'first']);
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        $sql = implode("\n", array_column($queries, 'sql'));
        static::assertCount(1, $queries);
        static::assertStringNotContainsString('pg_advisory_xact_lock', $sql);
        static::assertStringNotContainsString('FOR SHARE', $sql);
        $upsert = array_last($queries);
        static::assertStringStartsWith('INSERT', $upsert->sql);
        static::assertSame(['b', 'second', 'a', 'first'], array_values($upsert->parameters));
        static::assertSame(
            ['a' => 'first', 'b' => 'second', 'present' => 'ready'],
            $this->connection->fetchAllKeyValue('SELECT id, status FROM batched_rows ORDER BY id'),
        );
        static::assertFalse($unit->hasPendingChanges());
    }

    #[TestWith([true, 4], 'combine independent keys by shape regardless of column order')]
    #[TestWith([false, 8], 'retain the submission order when merging is disabled')]
    public function test_interleaved_inserts_upserts_and_updates_respect_the_merge_policy(
        bool $mergeWrites,
        int $statements,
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
                    new ColumnDefinition('units', type: 'integer', defaultExpression: '0'),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping(mergeWrites: $mergeWrites)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['batched_rows' => $rows], $adapter);

        $rows->withKey('a')->update([
            'status' => 'updated-a',
            'note' => 'note-a',
        ]);
        $rows->withKey('b')->insert(['status' => 'inserted-b', 'note' => 'note-b']);
        $rows->withKey('c')->upsert(['units' => new Increment(-2)]);
        $rows->withKey('d')->upsert(['status' => 'upserted-d', 'note' => 'note-d']);
        $rows->withKey('e')->update([
            'note' => null,
            'status' => 'updated-e',
        ]);
        $rows->withKey('f')->insert(['note' => 'note-f', 'status' => 'inserted-f']);
        $rows->withKey('g')->upsert(['units' => new Increment(3)]);
        $rows->withKey('h')->upsert(['note' => null, 'status' => 'upserted-h']);

        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_filter(array_column($this->trace->entries(), 'sql'));
        static::assertCount($statements, $sql);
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

    public function test_upserts_merge_repeated_keys_and_group_by_insert_only_columns(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE counts (id TEXT PRIMARY KEY, label TEXT, note TEXT, units INT NOT NULL)',
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'counts',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('label', type: 'text', nullable: true),
                    new ColumnDefinition('note', type: 'text', nullable: true),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['counts' => $rows], $adapter);
        $this->trace->clear();

        $rows->withKey('a')->upsert(['units' => new Increment(1)], onInsert: ['label' => 'first']);
        $rows->withKey('b')->upsert(['units' => new Increment(2)], onInsert: ['label' => 'second']);
        $rows->withKey('a')->upsert(['units' => new Increment(3)], onInsert: ['label' => 'ignored']);
        $rows->withKey('c')->upsert(['units' => new Increment(4)], onInsert: ['label' => 'third']);
        $rows->withKey('d')->upsert(['units' => new Increment(5)], onInsert: ['note' => 'note']);
        $this->connection->transactional($unit->flush(...));

        static::assertCount(2, array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertSame(
            [
                ['a', 'first',  null,   4],
                ['b', 'second', null,   2],
                ['c', 'third',  null,   4],
                ['d', null,     'note', 5],
            ],
            $this->connection->fetchAllNumeric('SELECT id, label, note, units FROM counts ORDER BY id'),
        );
    }

    public function test_an_insert_absorbs_an_increment_across_other_keys(): void
    {
        [$rows, $unit] = $this->stock();
        $rows->withKey('a')->update(['units' => new Increment(1)]);
        $rows->withKey('b')->insert(['units' => 10, 'event_count' => 1]);
        $rows->withKey('c')->update(['units' => new Increment(2)]);
        $rows->withKey('b')->update(['units' => new Increment(3)]);
        $this->connection->transactional($unit->flush(...));

        static::assertCount(2, array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertSame(
            ['a' => 21, 'b' => 13, 'c' => 32, 'd' => 40],
            $this->connection->fetchAllKeyValue('SELECT id, units FROM stock ORDER BY id'),
        );
    }

    public function test_a_json_update_cannot_join_a_batch_before_its_own_upsert(): void
    {
        [$rows, $unit] = $this->stock();
        $rows->withKey('a')->update(['payload' => new AppendJsonValue(1)]);
        $rows->withKey('b')->upsert(['units' => 10, 'event_count' => 1]);
        $rows->withKey('b')->update(['payload' => new AppendJsonValue(2)]);
        $this->connection->transactional($unit->flush(...));

        static::assertSame(
            ['a' => '[1]', 'b' => '[2]'],
            $this->connection->fetchAllKeyValue(
                "SELECT id, payload::text FROM stock WHERE id IN ('a', 'b') ORDER BY id",
            ),
        );
    }

    public function test_splitting_an_absolute_update_batch_keeps_interleaved_increments_together(): void
    {
        [$rows, $unit] = $this->stock();
        $this->connection->executeStatement('TRUNCATE stock');
        $this->connection->executeStatement('INSERT INTO stock SELECT id::text, 0, 0 FROM generate_series(1, 514) id');
        $this->trace->clear();

        $expected = [];
        for ($i = 1; $i <= 257; ++$i) {
            $fields = ['units' => $i, 'event_count' => $i + 1];
            $rows->withKey((string) ((2 * $i) - 1))->update($i % 2 ? $fields : array_reverse($fields));
            $rows->withKey((string) (2 * $i))->update(['units' => new Increment(-$i)]);
            $expected[] = [$i, $i + 1];
            $expected[] = [-$i, 0];
        }
        $this->connection->transactional($unit->flush(...));

        static::assertCount(3, array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertSame(
            $expected,
            $this->connection->fetchAllNumeric('SELECT units, event_count FROM stock ORDER BY id::integer'),
        );
    }

    #[TestWith([true], 'shared conflict calculation')]
    #[TestWith([false], 'plain upsert')]
    public function test_per_row_json_operands_preserve_the_preceding_upsert_batch(bool $computed): void
    {
        [$rows, $unit] = $this->stock();
        for ($i = 0; $i < 512; ++$i) {
            $rows->withKey((string) $i)->upsert(
                [
                    'units' => $computed ? new Increment(1) : 11,
                    'event_count' => $i,
                ],
                onInsert: $computed ? ['units' => 10] : [],
            );
        }
        for ($i = 0; $i < 512; ++$i) {
            $rows->withKey((string) $i)->update(['payload' => new AppendJsonValue($i)]);
        }
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        // A shared conflict calculation occupies one slot in the first 256 expressions.
        static::assertCount($computed ? 4 : 3, $sql);
        static::assertStringStartsWith('INSERT', $sql[0]);
        foreach (array_slice($sql, 1) as $update) {
            static::assertStringStartsWith('UPDATE', $update);
        }
        static::assertSame(
            512,
            $this->connection->fetchOne(
                'SELECT count(*) FROM stock WHERE units = 11 AND event_count::text = id AND payload->>0 = id',
            ),
        );
    }

    public function test_a_change_of_mapped_key_can_reuse_a_primary_key_after_deletion(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE editions (id INT PRIMARY KEY, version INT NOT NULL)');
        $this->connection->executeStatement('INSERT INTO editions VALUES (1, 1)');
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'editions',
                columns: [
                    new ColumnDefinition('id', type: 'integer'),
                    new ColumnDefinition('version', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping(key: ['id', 'version'], mergeWrites: false)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['editions' => $rows], $adapter);
        $rows->withKey(['id' => 2, 'version' => 1])->insert();
        $rows->withKey(['id' => 1, 'version' => 1])->delete();
        $rows->withKey(['id' => 1, 'version' => 2])->insert();
        $this->connection->transactional($unit->flush(...));

        static::assertSame(
            [[1, 2], [2, 1]],
            $this->connection->fetchAllNumeric('SELECT id, version FROM editions ORDER BY id'),
        );
    }

    public function test_an_insert_waits_for_another_key_to_release_a_unique_value(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE seats (id TEXT PRIMARY KEY, seat INT UNIQUE NOT NULL)');
        $this->connection->executeStatement("INSERT INTO seats VALUES ('b', 1)");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'seats',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('seat', type: 'integer'),
                ],
                primaryKey: ['id'],
                indexes: [new IndexDefinition('seat_idx', columns: ['seat'], unique: true)],
                attributes: [new BatchedRowMapping(mergeWrites: false)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['seats' => $rows], $adapter);
        $rows->withKey('a')->insert(['seat' => 3]);
        $rows->withKey('b')->update(['seat' => 2]);
        $rows->withKey('c')->insert(['seat' => 1]);
        $this->connection->transactional($unit->flush(...));

        static::assertSame(
            ['a' => 3, 'b' => 2, 'c' => 1],
            $this->connection->fetchAllKeyValue('SELECT id, seat FROM seats ORDER BY id'),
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
                attributes: [new OptimisticRowMapping()],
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

    /** @return array{BatchedRowSet, MappedTableUnitOfWork} */
    private function scopedStock(): array
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE stocks (id TEXT PRIMARY KEY, tenant INT NOT NULL, units INT NOT NULL)',
        );
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'stocks',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('tenant', type: 'integer'),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping(scope: ['tenant'])],
            ),
        )();
        static::assertInstanceOf(BatchedRowSet::class, $rows);
        return [$rows, new MappedTableUnitOfWork(['stocks' => $rows], $adapter)];
    }

    public function test_a_scoped_conflict_stops_computed_upserts_before_a_later_overflow(): void
    {
        [$rows, $unit] = $this->scopedStock();
        $this->connection->executeStatement("INSERT INTO stocks VALUES ('a', 1, 0), ('b', 2, 2147483647)");
        $this->trace->clear();

        foreach (['a', 'b'] as $id) {
            $rows->withKey($id, ['tenant' => 2])->upsert(['units' => new Increment(1)], onInsert: ['units' => 10]);
        }
        try {
            $this->connection->transactional($unit->flush(...));
            static::fail('The first row belongs to another tenant.');
        } catch (ConcurrencyException) {
            static::assertCount(1, array_filter(array_column($this->trace->entries(), 'sql')));
            static::assertSame(
                [['a', 0], ['b', 2_147_483_647]],
                $this->connection->fetchAllNumeric('SELECT id, units FROM stocks ORDER BY id'),
            );
        }
    }

    public function test_increment_and_delete_batches_keep_key_components_paired_with_their_scope(): void
    {
        [$rows, $unit] = $this->scopedStock();
        $special = 'a,"\\';
        $this->connection->executeStatement("INSERT INTO stocks VALUES (?, 1, 10), ('b', 2, 20), ('c', 1, 30)", [
            $special,
        ]);
        $this->trace->clear();

        foreach ([$special => 1, 'b' => 2, 'c' => 2] as $id => $tenant) {
            $rows->withKey($id, ['tenant' => $tenant])->update(['units' => new Increment(3)]);
        }
        foreach ([$special => 1, 'missing' => 2, 'c' => 2] as $id => $tenant) {
            $rows->withKey($id, ['tenant' => $tenant])->delete();
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $queries);
        static::assertCount(3, $queries[0]->parameters);
        static::assertCount(2, $queries[1]->parameters);
        static::assertSame(
            [['b', 23], ['c', 30]],
            $this->connection->fetchAllNumeric('SELECT id, units FROM stocks ORDER BY id'),
        );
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['plain_stock' => $rows], $adapter);
        $rows->withKey('a')->update(['status' => 'ready']);
        $rows->withKey('b')->update(['status' => 'archived']);
        $rows->withKey('c')->update(['units' => new Increment(2)]);
        $rows->withKey('d')->update(['units' => new Increment(-3)]);
        $rows->withKey('e')->delete();
        $rows->withKey('f')->delete();

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        static::assertSame(
            [['a', 'ready', 10], ['b', 'archived', 20], ['c', 'draft', 32], ['d', 'draft', 37]],
            $this->connection->fetchAllNumeric('SELECT id, status, units FROM plain_stock ORDER BY id'),
        );
        $this->assertFlushSnapshot('plain-updates-increments-and-deletes');
    }

    public function test_list_writes_and_creation_conditions_flush_without_reading_rows(): void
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['lists' => $rows], $adapter);
        $this->trace->clear();
        foreach (['a', 'b'] as $id) {
            $rows->withKey($id)->insertIfAbsent(new RowChanges()->appendJsonValue('payload', $id));
        }
        $rows->withKey('c')->upsert(new RowChanges()->addJsonValueIfAbsent('payload', 'c')->set(
            'status',
            'ready',
            when: RowCondition::equals('payload', ['c']),
        ));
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['documents' => $rows], $adapter);
        $changes = new RowChanges();
        if (null !== $mergedAttempts) {
            $changes = $changes->mergeJsonObject('payload', ['attempts' => $mergedAttempts]);
        }
        $rows->withKey('doc')->update($changes->incrementJsonKey('payload', 'attempts', 1));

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
                attributes: [new OptimisticRowMapping()],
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

    public function test_conditional_updates_share_an_expression_shape_across_unrelated_increments(): void
    {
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['conditional_rows' => $rows], $adapter);
        $conditional = static function (string $id, string $status, int $delta, RowCondition $threshold) use (
            $rows,
        ): void {
            $rows->withKey($id)->update(
                new RowChanges()
                    ->increment('units', $delta, when: RowCondition::equals('status', $status))
                    ->increment('units', 1, when: $threshold)
                    ->set('status', 'done'),
            );
        };
        $conditional('a', 'draft', 2, RowCondition::atLeast('units', 4));
        $conditional('b', 'draft', 7, RowCondition::atLeast('units', 3));
        $rows->withKey('c')->update(['units' => new Increment(2)]);
        $rows->withKey('d')->update(['units' => new Increment(-2)]);
        $conditional('e', 'draft', 3, RowCondition::atLeast('units', 9));
        $conditional('f', 'queue', 1, RowCondition::atLeast('units', 6));
        $conditional('g', 'draft', 1, RowCondition::equals('units', 5));

        $this->trace->during('flush', fn() => $this->connection->transactional($unit->flush(...)));

        $keys = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        $statements = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => 'flush' === $entry->phase && null !== $entry->sql,
        ));
        static::assertSame(
            [['a', 'b', 'e', 'f'], ['c', 'd'], ['g']],
            array_map(static fn(SqlTraceEntry $entry): array => array_values(array_intersect(
                $entry->parameters,
                $keys,
            )), $statements),
        );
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
        $this->assertFlushSnapshot('conditional-updates');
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
                attributes: [new OptimisticRowMapping()],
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

    public function test_replacements_batch_deletes_before_inserts_and_roll_back_on_conflict(): void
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['replaced_rows' => $rows], $adapter);
        $buffer = static function (string $replacementKey) use ($rows): void {
            $rows->withKey('a')->delete();
            $rows->withKey('b')->delete();
            $rows->withKey('c')->delete();
            $rows->withKey('c')->insert(['status' => 'new-c']);
            $rows->withKey('d')->delete();
            $rows->withKey($replacementKey)->insert(['status' => 'new-d']);
        };

        $buffer('c');
        try {
            $this->connection->transactional($unit->flush(...));
            static::fail('The second insertion of c must fail.');
        } catch (ConcurrencyException) {
            static::assertSame(
                ['a', 'b', 'c', 'd'],
                $this->connection->fetchFirstColumn('SELECT id FROM replaced_rows ORDER BY id'),
            );
        }
        $unit->clear();
        $buffer('d');
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertStringStartsWith('DELETE', $sql[0]);
        static::assertStringStartsWith('INSERT', $sql[1]);
        static::assertSame(
            [
                ['c', 'new-c', 'default'],
                ['d', 'new-d', 'default'],
            ],
            $this->connection->fetchAllNumeric('SELECT id, status, note FROM replaced_rows ORDER BY id'),
        );
    }

    /** @param list<string> $commands */
    #[TestWith([false, true, ['DELETE', 'INSERT']], 'independent owners')]
    #[TestWith([true, true, ['DELETE', 'INSERT']], 'independent owners with a check')]
    #[TestWith([true, false, ['DELETE', 'INSERT', 'DELETE', 'DELETE', 'INSERT']], 'ordered constrained table')]
    public function test_reconciliations_share_statements_only_across_independent_owners(
        bool $constrained,
        bool $mergeWrites,
        array $commands,
    ): void {
        $check = $constrained ? "CHECK (id <> '')" : '';
        $this->connection->executeStatement(
            "CREATE TEMP TABLE reconciled_rows (owner TEXT, id TEXT {$check}, PRIMARY KEY (owner, id))",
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
                    new ColumnDefinition('id', type: 'text', constraints: $constrained ? [$check] : []),
                ],
                primaryKey: ['owner', 'id'],
                attributes: [new BatchedRowMapping(ownerColumns: ['owner'], mergeWrites: $mergeWrites)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['reconciled_rows' => $rows], $adapter);
        $rows->reconcileForOwner(['owner' => 'a'], [new MappedRow(['owner' => 'a', 'id' => 'keep'], [])]);
        $rows->reconcileForOwner(['owner' => 'b'], []);
        $rows->reconcileForOwner(['owner' => 'd'], [new MappedRow(['owner' => 'd', 'id' => 'new'], [])]);
        $this->trace->clear();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertSame($commands, array_map(static fn(string $query): string => explode(' ', $query, 2)[0], $sql));
        static::assertSame(
            [['a', 'keep'], ['c', 'keep'], ['d', 'new']],
            $this->connection->fetchAllNumeric('SELECT owner, id FROM reconciled_rows ORDER BY owner, id'),
        );

        $rows->reconcileForOwner(['owner' => 'a'], [new MappedRow(['owner' => 'a', 'id' => 'temporary'], [])]);
        $rows->reconcileForOwner(['owner' => 'c'], []);
        $rows->reconcileForOwner(['owner' => 'a'], [new MappedRow(['owner' => 'a', 'id' => 'final'], [])]);
        $this->connection->transactional($unit->flush(...));
        static::assertSame(
            [['a', 'final'], ['d', 'new']],
            $this->connection->fetchAllNumeric('SELECT owner, id FROM reconciled_rows ORDER BY owner, id'),
        );
    }

    public function test_large_upserts_keep_nullable_values_and_insert_candidates_paired_with_their_keys(): void
    {
        $this->connection->executeStatement(
            'CREATE TEMP TABLE counters (id integer PRIMARY KEY, label text, units integer NOT NULL)',
        );
        $this->connection->executeStatement("INSERT INTO counters VALUES (1, 'old', 10)");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'counters',
                columns: [
                    new ColumnDefinition('id', type: 'integer'),
                    new ColumnDefinition('label', type: 'text', nullable: true),
                    new ColumnDefinition('units', type: 'integer'),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['counters' => $rows], $adapter);
        $this->trace->clear();

        $expected = [];
        for ($id = 1; $id <= 100; ++$id) {
            $label = [null, 'NULL', 'x,"\\', ''][($id - 1) % 4];
            $rows->withKey($id)->upsert(['label' => $label, 'units' => new Increment(2)], onInsert: ['units' => $id]);
            $expected[] = [$id, $label, 1 === $id ? 12 : $id + 2];
        }
        $this->connection->transactional($unit->flush(...));
        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(1, $queries);
        static::assertCount(4, $queries[0]->parameters);
        static::assertSame($expected, $this->connection->fetchAllNumeric('SELECT * FROM counters ORDER BY id'));
    }

    /** @return array{BatchedRowSet, MappedTableUnitOfWork} */
    private function stock(): array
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
                attributes: [new BatchedRowMapping()],
            ),
        ]);
        $rows = $adapter->compileRowSet($schema->table('stock'))();
        static::assertInstanceOf(BatchedRowSet::class, $rows);
        $unit = new MappedTableUnitOfWork(['stock' => $rows], $adapter);
        $this->trace->clear();

        return [$rows, $unit];
    }

    public function test_compound_conditions_share_one_update_with_each_rows_own_operands(): void
    {
        [$rows, $unit] = $this->stock();
        foreach (['a' => 19, 'c' => 30, 'd' => 41] as $id => $limit) {
            $threshold = RowCondition::greaterThan('units', $limit);
            $eligible = RowCondition::any(
                RowCondition::all($threshold, RowCondition::notEquals('id', 'd')),
                RowCondition::all(RowCondition::not($threshold), RowCondition::equals('id', 'c')),
            );
            $rows->withKey($id)->update(new RowChanges()->increment('event_count', 10, when: $eligible));
        }
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringStartsWith('UPDATE ', $sql[0]);
        static::assertSame(
            ['a' => 11, 'c' => 12, 'd' => 3],
            $this->connection->fetchAllKeyValue('SELECT id, event_count FROM stock ORDER BY id'),
        );
    }

    public function test_upserts_share_the_combined_conflict_delta_across_keys(): void
    {
        [$rows, $unit] = $this->stock();
        foreach (['a', 'b', 'a', 'c', 'd', 'e'] as $index => $id) {
            $rows->withKey($id)->upsert([
                'units' => new Increment($index < 4 ? 1 : 2),
                'event_count' => new Increment($index + 1),
            ], onInsert: ['units' => 10 * ($index + 1)]);
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $queries);
        static::assertStringContainsString('VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?) ON CONFLICT', $queries[0]->sql);
        static::assertCount(10, $queries[0]->parameters);
        static::assertSame(2, array_last($queries[0]->parameters));
        static::assertStringContainsString('VALUES (?, ?, ?), (?, ?, ?) ON CONFLICT', $queries[1]->sql);
        static::assertCount(7, $queries[1]->parameters);
        static::assertSame(1, array_last($queries[1]->parameters));
        static::assertSame(
            [['a', 22, 5], ['b', 21, 2], ['c', 31, 6], ['d', 42, 8], ['e', 62, 6]],
            $this->connection->fetchAllNumeric('SELECT id, units, event_count FROM stock ORDER BY id'),
        );
    }

    public function test_a_delete_cancels_the_insert_without_sql_and_absorbs_updates_to_other_deleted_rows(): void
    {
        [$rows, $unit] = $this->stock();
        $new = $rows->withKey('b');
        $new->insert(['units' => 10, 'event_count' => 1]);
        $new->update(['units' => new Increment(1)]);
        $new->delete();
        static::assertNull($new->get());
        static::assertSame([null], $rows->getMany(['b']));
        static::assertFalse($unit->hasPendingChanges());
        $unit->flush();
        static::assertSame([], $this->trace->entries());

        $rows->withKey('a')->update(['units' => new Increment(PHP_INT_MAX)]);
        $rows->withKey('c')->upsert(['units' => 10, 'event_count' => 1]);
        $rows->withKey('d')->insertIfAbsent(['units' => 10, 'event_count' => 1]);
        foreach (['a', 'c', 'd', 'a'] as $id) {
            $rows->withKey($id)->delete();
        }
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringStartsWith('DELETE', $sql[0]);
        static::assertSame([], $this->connection->fetchFirstColumn('SELECT id FROM stock'));
    }

    public function test_repeated_conditional_inserts_and_increments_share_one_upsert(): void
    {
        [$rows, $unit] = $this->stock();
        foreach (['a', 'b', 'c'] as $id) {
            $row = $rows->withKey($id);
            $row->insertIfAbsent(['units' => 10, 'event_count' => 20]);
            $row->insertIfAbsent(['units' => 90, 'event_count' => 80]);
            $row->update(['units' => new Increment(2)]);
            $row->update(['units' => new Increment(3)]);
        }
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringContainsString('ON CONFLICT ("id") DO UPDATE', $sql[0]);
        static::assertSame(
            [['a', 25, 1], ['b', 15, 20], ['c', 35, 2]],
            $this->connection->fetchAllNumeric("SELECT id, units, event_count FROM stock WHERE id <> 'd' ORDER BY id"),
        );
    }

    public function test_implicit_and_explicit_null_lists_share_one_upsert_after_an_append(): void
    {
        [$rows, $unit] = $this->stock();
        $this->connection->executeStatement("UPDATE stock SET payload = '[0]' WHERE id IN ('a', 'c')");
        $this->trace->clear();
        $explicit = ['payload' => null];
        foreach (['a' => [], 'b' => [], 'c' => $explicit, 'e' => $explicit] as $id => $list) {
            $row = $rows->withKey($id);
            $row->insertIfAbsent(['units' => 10, 'event_count' => 1] + $list);
            $row->update(['payload' => new AppendJsonValue(1)]);
        }
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringContainsString('ON CONFLICT ("id") DO UPDATE', $sql[0]);
        static::assertJsonStringEqualsJsonString(
            '{"a":[0,1],"b":[1],"c":[0,1],"e":[1]}',
            $this->connection->fetchOne("SELECT jsonb_object_agg(id, payload) FROM stock WHERE id <> 'd'"),
        );
    }

    public function test_a_final_assignment_replaces_both_sides_of_an_upsert_increment(): void
    {
        [$rows, $unit] = $this->stock();
        foreach (['a', 'b'] as $id) {
            $row = $rows->withKey($id);
            $row->upsert(['units' => new Increment(1), 'event_count' => 8], onInsert: ['units' => 40]);
            $row->update(['units' => 7]);
        }
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(1, $sql);
        static::assertStringNotContainsString(' + ', $sql[0]);
        static::assertSame(
            [7, 7],
            $this->connection->fetchFirstColumn("SELECT units FROM stock WHERE id IN ('a', 'b')"),
        );
    }

    public function test_json_runs_bind_a_single_list_or_delta_without_loading_the_base(): void
    {
        [$rows, $unit] = $this->stock();
        $this->connection->executeStatement(<<<'SQL'
            UPDATE stock SET payload = '{"count":9}' WHERE id = 'c'
            SQL);
        $this->trace->clear();
        $list = $rows->withKey('a');
        $other = $rows->withKey('d');
        $counter = $rows->withKey('c');
        for ($i = 0; $i < 25; ++$i) {
            $list->update(['payload' => new AppendJsonValue($i)]);
            $other->update(['payload' => new AppendJsonValue(24 - $i)]);
        }
        for ($i = 0; $i < 25; ++$i) {
            $counter->update(['payload' => new IncrementJsonKey('count', 1)]);
        }
        $this->connection->transactional($unit->flush(...));
        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertSame(1, substr_count($sql[0], '||'));
        static::assertSame(1, substr_count($sql[1], 'jsonb_set'));
        static::assertJsonStringEqualsJsonString(
            json_encode(range(0, 24), JSON_THROW_ON_ERROR),
            $this->connection->fetchOne("SELECT payload FROM stock WHERE id = 'a'"),
        );
        static::assertJsonStringEqualsJsonString(
            json_encode(range(24, 0), JSON_THROW_ON_ERROR),
            $this->connection->fetchOne("SELECT payload FROM stock WHERE id = 'd'"),
        );
        static::assertJsonStringEqualsJsonString(
            '{"count":34}',
            $this->connection->fetchOne("SELECT payload FROM stock WHERE id = 'c'"),
        );
    }

    public function test_unmerged_writes_preserve_sequence_defaults_observed_by_later_inserts(): void
    {
        $this->connection->executeStatement('CREATE TEMP TABLE tickets (id TEXT PRIMARY KEY, number BIGSERIAL)');
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'tickets',
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('number', type: 'bigint', defaultExpression: "nextval('tickets_number_seq')"),
                ],
                primaryKey: ['id'],
                attributes: [new BatchedRowMapping(mergeWrites: false)],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['tickets' => $rows], $adapter);
        $rows->withKey('a')->insert();
        $rows->withKey('a')->delete();
        $rows->withKey('b')->insert();
        $rows->withKey('b')->insertIfAbsent();
        $rows->withKey('b')->update(['number' => 40]);
        $rows->withKey('c')->insert();
        $rows->withKey('c')->update(['number' => 50]);
        $rows->withKey('d')->insert();
        $rows->withKey('e')->insertIfAbsent();
        $rows->withKey('e')->update(new RowChanges()->set('number', 60, when: RowCondition::equals('number', 6)));
        $rows->withKey('f')->insert();
        $this->connection->transactional($unit->flush(...));
        static::assertSame(
            [['b', 40], ['c', 50], ['d', 5], ['e', 60], ['f', 7]],
            $this->connection->fetchAllNumeric('SELECT id, number FROM tickets ORDER BY id'),
        );
    }

    /** @return array{BatchedRowSet, MappedTableUnitOfWork} */
    private function nodes(ForeignKeyAction $onDelete, bool $withSequence): array
    {
        $number = $withSequence ? ', number BIGSERIAL' : '';
        $this->connection->executeStatement(
            "CREATE TEMP TABLE nodes (id TEXT PRIMARY KEY, parent TEXT NOT NULL REFERENCES nodes(id) ON DELETE {$onDelete->value}{$number})",
        );
        $this->connection->executeStatement("INSERT INTO nodes (id, parent) VALUES ('root', 'root')");
        $adapter = new PostgresMappedTableAdapter($this->connection);
        $columns = [new ColumnDefinition('id', type: 'text'), new ColumnDefinition('parent', type: 'text')];
        if ($withSequence) {
            $columns[] = new ColumnDefinition(
                'number',
                type: 'bigint',
                defaultExpression: "nextval('nodes_number_seq')",
            );
        }
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'nodes',
                columns: $columns,
                primaryKey: ['id'],
                foreignKeys: ['parent' => new ForeignKeyDefinition('nodes', ['parent' => 'id'], onDelete: $onDelete)],
                attributes: [new BatchedRowMapping(scope: ['parent'], mergeWrites: false)],
            ),
        )();
        static::assertInstanceOf(BatchedRowSet::class, $rows);
        return [$rows, new MappedTableUnitOfWork(['nodes' => $rows], $adapter)];
    }

    public function test_a_child_insert_cannot_move_ahead_of_its_parent_upsert(): void
    {
        [$rows, $unit] = $this->nodes(ForeignKeyAction::NoAction, false);
        $rows->withKey('sibling', ['parent' => 'root'])->insert();
        $rows->withKey('p', ['parent' => 'root'])->upsert();
        $rows->withKey('c', ['parent' => 'p'])->insert();
        $this->connection->transactional($unit->flush(...));
        static::assertSame(
            ['c' => 'p', 'p' => 'root', 'root' => 'root', 'sibling' => 'root'],
            $this->connection->fetchAllKeyValue('SELECT id, parent FROM nodes ORDER BY id'),
        );
    }

    #[TestWith([ForeignKeyAction::Cascade], 'the parent delete removes the child')]
    #[TestWith([ForeignKeyAction::NoAction], 'the child consumes a sequence value before its delete')]
    public function test_a_child_can_depend_on_a_temporary_parent_in_the_same_table(ForeignKeyAction $onDelete): void
    {
        $explicitDelete = ForeignKeyAction::NoAction === $onDelete;
        [$rows, $unit] = $this->nodes($onDelete, $explicitDelete);
        $parent = $rows->withKey('p', ['parent' => 'root']);
        $parent->insert($explicitDelete ? ['number' => 10] : []);
        $child = $rows->withKey('c', ['parent' => 'p']);
        $child->insert();
        if ($explicitDelete) {
            $child->delete();
        }
        $parent->delete();
        $this->connection->transactional($unit->flush(...));
        static::assertSame(['root'], $this->connection->fetchFirstColumn('SELECT id FROM nodes'));
        if ($explicitDelete) {
            static::assertSame(2, $this->connection->fetchOne("SELECT currval('nodes_number_seq')"));
        }
    }

    public function test_a_batch_binds_identical_deltas_once_before_the_values_for_each_key(): void
    {
        [$rows, $unit] = $this->stock();
        foreach (['a', 'c', 'd'] as $id) {
            $rows->withKey($id)->update([
                'tags' => [$id],
                'units' => new Increment(-2),
                'event_count' => new Increment(3_000_000_000),
            ]);
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(1, $queries);
        static::assertCount(8, $queries[0]->parameters);
        static::assertSame([-2, 3_000_000_000], array_slice($queries[0]->parameters, 0, 2));
        static::assertSame(
            [
                ['a', 18, 3_000_000_001, '{a}'],
                ['c', 28, 3_000_000_002, '{c}'],
                ['d', 38, 3_000_000_003, '{d}'],
            ],
            $this->connection->fetchAllNumeric('SELECT id, units, event_count, tags FROM stock ORDER BY id'),
        );
    }

    #[TestWith([false], 'one key per operation')]
    #[TestWith([true], 'alternating keys')]
    public function test_repeated_increments_bind_one_delta_per_column_and_key(bool $alternate): void
    {
        [$rows, $unit] = $this->stock();
        for ($i = 0; $i < 10; ++$i) {
            $rows->withKey('a')->update(['units' => new Increment(2), 'event_count' => new Increment(3_000_000_000)]);
            if ($alternate) {
                $rows->withKey('c')->update(['units' => new Increment(3), 'event_count' => new Increment(4)]);
            }
        }
        for ($i = 0; $i < 10; ++$i) {
            $rows->withKey('b')->upsert(['units' => new Increment(-2), 'event_count' => new Increment(-1)]);
            if ($alternate) {
                $rows->withKey('a')->upsert(['units' => new Increment(-1), 'event_count' => new Increment(-2)]);
            }
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $queries);
        static::assertStringStartsWith('UPDATE', $queries[0]->sql);
        static::assertStringStartsWith('INSERT', $queries[1]->sql);
        foreach ($queries as $query) {
            static::assertCount($alternate ? 6 : 3, $query->parameters);
        }
        static::assertSame(
            [
                $alternate ? ['a', 30, 29_999_999_981] : ['a', 40, 30_000_000_001],
                ['b', -20, -10],
                $alternate ? ['c', 60, 42] : ['c', 30, 2],
                ['d', 40, 3],
            ],
            $this->connection->fetchAllNumeric('SELECT id, units, event_count FROM stock ORDER BY id'),
        );
    }

    #[TestWith([true], 'ordered edits')]
    #[TestWith([false], 'successive updates')]
    public function test_increments_after_an_assignment_bind_only_the_final_value(bool $ordered): void
    {
        [$rows, $unit] = $this->stock();
        $row = $rows->withKey('c');
        if ($ordered) {
            $changes = new RowChanges()->set('units', 10);
            for ($i = 0; $i < 10; ++$i) {
                $changes = $changes->increment('units', 1);
            }
            $row->update($changes);
        } else {
            $row->update(['units' => 10]);
            for ($i = 0; $i < 10; ++$i) {
                $row->update(['units' => new Increment(1)]);
            }
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(1, $queries);
        static::assertSame('UPDATE "stock" SET "units" = ? WHERE "id" = ?', $queries[0]->sql);
        static::assertSame([20, 'c'], array_values($queries[0]->parameters));
        static::assertSame(20, $this->connection->fetchOne("SELECT units FROM stock WHERE id = 'c'"));
    }

    #[TestWith(['insert', 'b'], 'strict insert')]
    #[TestWith(['upsert', 'b'], 'upsert creates')]
    #[TestWith(['upsert', 'c'], 'upsert conflicts')]
    public function test_increments_after_a_literal_insert_or_upsert_only_bind_the_final_row(
        string $mode,
        string $id,
    ): void {
        [$rows, $unit] = $this->stock();
        $row = $rows->withKey($id);
        $row->{$mode}(['units' => 10, 'event_count' => 7]);
        for ($i = 0; $i < 10; ++$i) {
            $row->update(['units' => new Increment(1)]);
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(1, $queries);
        static::assertStringStartsWith('INSERT INTO "stock"', $queries[0]->sql);
        static::assertSame('upsert' === $mode, str_contains($queries[0]->sql, 'ON CONFLICT'));
        static::assertSame([$id, 20, 7], array_values($queries[0]->parameters));
        static::assertSame(
            [20, 7],
            $this->connection->fetchNumeric('SELECT units, event_count FROM stock WHERE id = ?', [$id]),
        );
    }

    public function test_mixed_increments_bind_only_the_net_delta_for_updates_and_upserts(): void
    {
        [$rows, $unit] = $this->stock();
        $deltas = array_merge(...array_fill(0, 25, [2, -5, 4, -1]));
        $deltas[] = 1;
        foreach ($deltas as $delta) {
            $rows->withKey('a')->update(['units' => new Increment($delta)]);
        }
        foreach ($deltas as $delta) {
            $rows->withKey('b')->upsert(['units' => new Increment($delta), 'event_count' => new Increment(1)]);
        }
        $this->connection->transactional($unit->flush(...));

        $queries = array_values(array_filter(
            $this->trace->entries(),
            static fn(SqlTraceEntry $entry): bool => null !== $entry->sql,
        ));
        static::assertCount(2, $queries);
        static::assertStringStartsWith('UPDATE', $queries[0]->sql);
        static::assertSame([1, 'a'], array_values($queries[0]->parameters));
        static::assertStringStartsWith('INSERT', $queries[1]->sql);
        static::assertSame(['b', 1, 101], array_values($queries[1]->parameters));
        static::assertSame(
            [['a', 21, 1], ['b', 1, 101]],
            $this->connection->fetchAllNumeric(
                "SELECT id, units, event_count FROM stock WHERE id IN ('a', 'b') ORDER BY id",
            ),
        );
    }

    public function test_increment_writes_batch_by_shape_without_reading_rows(): void
    {
        [$rows, $unit] = $this->stock();
        $rows->withKey('a')->upsert(['units' => new Increment(-2), 'event_count' => new Increment(1)]);
        $rows->withKey('b')->upsert(['units' => new Increment(2), 'event_count' => new Increment(1)]);
        $rows->withKey('a')->update(['units' => new Increment(-1)]);
        $rows->withKey('c')->update(['tags' => ['one'], 'units' => new Increment(3)]);
        $rows->withKey('d')->update(['units' => new Increment(-4), 'tags' => ['two', 'three']]);
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertStringStartsWith('INSERT', $sql[0]);
        static::assertStringContainsString('VALUES (?, ?, ?), (?, ?, ?)', $sql[0]);
        static::assertStringStartsWith('UPDATE', $sql[1]);
        static::assertStringContainsString('VALUES (?::text, ?::text[], ?::bigint)', $sql[1]);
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
        $rows->withKey('c')->update(['units' => new Increment(1)]);
        $rows->withKey('missing-update')->update(['units' => new Increment(1)]);
        $rows->withKey('b')->delete();
        $rows->withKey('missing-delete')->delete();
        $this->connection->transactional($unit->flush(...));

        $sql = array_values(array_filter(array_column($this->trace->entries(), 'sql')));
        static::assertCount(2, $sql);
        static::assertStringStartsWith('UPDATE', $sql[0]);
        static::assertStringStartsWith('DELETE', $sql[1]);
        static::assertStringContainsString('mapped_target."units" + ?::bigint FROM unnest(?::text[])', $sql[0]);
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
                attributes: [new BatchedRowMapping()],
            ),
        )();
        $unit = new MappedTableUnitOfWork(['conditional_types' => $rows], $adapter);
        foreach (['a' => 1, 'b' => -1] as $id => $level) {
            $rows->withKey($id)->update(new RowChanges()->set(
                'status',
                'approved',
                when: RowCondition::equals('level', $level),
            )->set('status', 'exact', when: RowCondition::equals('recorded', '2026-01-01 12:00:00.1234')));
        }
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

    public function test_plan_folds_the_update_into_the_first_insert_and_the_trace_shows_one_batch_and_cleanup(): void
    {
        $inspection = $this->inspect('batch-writes');
        static::assertTrue($inspection->succeeded());
        static::assertSame(
            [RowUpdatePlan::MODE_INSERT, RowUpdatePlan::MODE_INSERT, RowUpdatePlan::MODE_INSERT],
            array_column($inspection->plan->rowUpdates, 'mode'),
        );
        static::assertSame(
            [['status' => 'active'], ['status' => 'active'], ['note' => 'note only']],
            array_column($inspection->plan->rowUpdates, 'setColumns'),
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

    private function ownerReadRows(): OptimisticRowSet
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
                attributes: [new OptimisticRowMapping(ownerColumns: ['owner_id'])],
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
                attributes: [new OptimisticRowMapping(ownerColumns: ['tenant', 'owner_id'])],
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
                attributes: [new OptimisticRowMapping()],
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
            new Scenario(static function (OptimisticRowSet $rows): void {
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
        $inspection = $inspector->run(new Scenario(static function (OptimisticRowSet $rows) use ($error): void {
            $rows->withKey('a')->insert()->setColumn('status', 'pending');
            throw $error;
        }));
        static::assertSame($error, $inspection->error);
        static::assertCount(1, $inspection->plan->rowUpdates);
        static::assertSame([], $this->scenarioEntries($inspection));
        $this->assertCleanedUp($inspection);
        $next = $inspector->run(new Scenario(static function (OptimisticRowSet $rows): void {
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
            static function (OptimisticRowSet $rows): void {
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
