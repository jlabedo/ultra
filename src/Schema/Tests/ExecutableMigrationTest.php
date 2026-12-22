<?php

declare(strict_types=1);

namespace Ultra\Schema\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\Operations\AddColumn;
use Ultra\Schema\Operations\AddIndex;
use Ultra\Schema\Operations\AlterColumn;
use Ultra\Schema\Operations\CreateTable;
use Ultra\Schema\Operations\DropColumn;
use Ultra\Schema\Operations\DropIndex;
use Ultra\Schema\Operations\DropTable;
use Ultra\Schema\Operations\RenameColumn;
use Ultra\Schema\Operations\RenameIndex;
use Ultra\Schema\Operations\RenameTable;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;
use Ultra\Schema\SqlType;
use Ultra\Schema\TableDefinition;
use Ultra\Schema\Tests\Support\MigrationTestCase;

/** @internal */
#[CoversClass(PostgresSqlGenerator::class)]
#[CoversClass(SchemaReconciler::class)]
#[CoversClass(ColumnDefinition::class)]
#[CoversClass(IndexDefinition::class)]
#[CoversClass(TableDefinition::class)]
#[CoversClass(SchemaDefinition::class)]
final class ExecutableMigrationTest extends MigrationTestCase
{
    public function test_renames_keep_data_and_dependent_operations_use_resolved_names(): void
    {
        $current = new TableDefinition(
            't',
            'users',
            [
                new ColumnDefinition('id', type: SqlType::fromSql('uuid')),
                new ColumnDefinition('name', 'full_name', SqlType::fromSql('text')),
                new ColumnDefinition('score', type: SqlType::fromSql('integer'), defaultExpression: '0'),
                new ColumnDefinition('retired', type: SqlType::fromSql('text'), nullable: true),
            ],
            [
                new IndexDefinition('lookup', 'users_name_idx', ['full_name', 'retired']),
                new IndexDefinition('retired-idx', 'users_id_idx', ['id']),
            ],
        );
        $created = new ColumnDefinition(
            'created',
            'created_at',
            SqlType::fromSql('timestamp with time zone'),
            defaultExpression: 'now()',
        );
        $target = new TableDefinition(
            't',
            'app"users',
            [
                $current->columns[0],
                new ColumnDefinition('name', 'display"name', SqlType::fromSql('text')),
                new ColumnDefinition(
                    'score',
                    'points',
                    SqlType::fromSql('bigint'),
                    nullable: true,
                    defaultExpression: '42',
                ),
                $created,
                new ColumnDefinition('extra', type: SqlType::fromSql('text'), nullable: true),
            ],
            [new IndexDefinition('lookup', 'app"name_idx', ['display"name'], unique: true)],
        );
        $this->create($current);
        $this->connection->executeStatement(
            "INSERT INTO users (id, full_name) VALUES ('00000000-0000-0000-0000-000000000001', 'Ada')",
        );
        $operations = new SchemaReconciler()->reconcile(
            new SchemaDefinition([$current]),
            new SchemaDefinition([$target]),
        );
        static::assertEquals(
            [
                new RenameTable('users', 'app"users'),
                new DropIndex('app"users', 'users_name_idx'),
                new DropIndex('app"users', 'users_id_idx'),
                new RenameColumn('app"users', 'full_name', 'display"name'),
                new RenameColumn('app"users', 'score', 'points'),
                new AlterColumn('app"users', 'points', SqlType::fromSql('bigint'), true, '42'),
                new AddColumn('app"users', $created),
                new AddColumn('app"users', $target->columns[4]),
                new DropColumn('app"users', 'retired'),
                new AddIndex('app"users', $target->indexes[0]),
            ],
            $operations,
        );
        $this->execute($operations);
        static::assertSame(
            ['display"name' => 'Ada', 'points' => 0, 'extra' => null],
            $this->connection->fetchAssociative('SELECT "display""name", points, extra FROM "app""users"'),
        );
        static::assertTrue($this->connection->fetchOne('SELECT created_at IS NOT NULL FROM "app""users"'));
        static::assertSame(
            ['app"name_idx'],
            $this->connection->fetchFirstColumn('SELECT indexname FROM pg_indexes WHERE schemaname = current_schema()'),
        );
        static::assertTrue($this->connection->fetchOne(
            'SELECT indisunique FROM pg_index JOIN pg_class ON indexrelid = oid WHERE relname = ? AND relnamespace = current_schema()::regnamespace',
            ['app"name_idx'],
        ));
        static::assertSame('managed-by:ultra', $this->connection->fetchOne(
            "SELECT obj_description(oid, 'pg_class') FROM pg_class WHERE relname = ? AND relnamespace = current_schema()::regnamespace",
            ['app"name_idx'],
        ));
        static::assertNull($this->connection->fetchOne(
            "SELECT col_description(attrelid, attnum) FROM pg_attribute JOIN pg_class ON attrelid = oid WHERE relname = ? AND attname = 'created_at' AND relnamespace = current_schema()::regnamespace",
            ['app"users'],
        ));
        static::assertSame(
            [],
            new SchemaReconciler()->reconcile(new SchemaDefinition([$target]), new SchemaDefinition([$target])),
        );
    }

    public function test_removed_identities_are_dropped_and_new_identities_are_created(): void
    {
        $current = new TableDefinition(
            't',
            'users',
            [
                new ColumnDefinition('keep', type: SqlType::fromSql('text')),
                new ColumnDefinition('old', type: SqlType::fromSql('text')),
            ],
            [
                new IndexDefinition('keep', 'keep_idx', ['keep']),
                new IndexDefinition(
                    'old',
                    'old_idx',
                    rawSql: 'CREATE INDEX old_idx ON users (keep) WHERE old IS NOT NULL',
                ),
            ],
        );
        $new = new TableDefinition(
            'new',
            'accounts',
            [new ColumnDefinition('id', type: SqlType::fromSql('uuid'))],
            [
                new IndexDefinition('lookup', 'accounts_id_idx', ['id'], unique: true),
                new IndexDefinition(
                    'hash',
                    'accounts_hash_idx',
                    rawSql: 'CREATE INDEX accounts_hash_idx ON accounts USING HASH (id)',
                ),
            ],
        );
        $target = new TableDefinition(
            't',
            'users',
            [
                $current->columns[0],
                new ColumnDefinition('new', type: SqlType::fromSql('bigint'), nullable: true),
            ],
            [
                new IndexDefinition('new', 'new_idx', ['new']),
                new IndexDefinition('keep', 'keep_renamed_idx', ['keep']),
            ],
        );
        $this->create($current);
        $this->connection->insert('users', ['keep' => 'Ada', 'old' => 'obsolete']);
        $this->create(new TableDefinition('old', 'retired', [new ColumnDefinition(
            'id',
            type: SqlType::fromSql('uuid'),
        )]));
        $operations = new SchemaReconciler()->reconcile(new SchemaDefinition([
            $current,
            new TableDefinition('old', 'retired'),
        ]), new SchemaDefinition([$new, $target]));
        static::assertEqualsCanonicalizing(
            [
                new AddColumn('users', $target->columns[1]),
                new DropColumn('users', 'old'),
                new AddIndex('users', $target->indexes[0]),
                new RenameIndex('users', 'keep_idx', 'keep_renamed_idx'),
                new DropIndex('users', 'old_idx'),
                new CreateTable($new),
                new DropTable('retired'),
            ],
            $operations,
        );
        $this->execute($operations);
        static::assertSame(
            ['keep' => 'Ada', 'new' => null],
            $this->connection->fetchAssociative('SELECT * FROM users'),
        );
        static::assertSame(
            ['accounts', 'users'],
            $this->connection->fetchFirstColumn(
                'SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename',
            ),
        );
        static::assertSame(
            ['keep', 'new'],
            $this->connection->fetchFirstColumn(
                "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'users' ORDER BY ordinal_position",
            ),
        );
        static::assertSame(
            ['accounts_hash_idx', 'accounts_id_idx', 'keep_renamed_idx', 'new_idx'],
            $this->connection->fetchFirstColumn(
                'SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() ORDER BY indexname',
            ),
        );
        static::assertTrue($this->connection->fetchOne(
            "SELECT indisunique FROM pg_index WHERE indexrelid = 'accounts_id_idx'::regclass",
        ));
        static::assertSame(['managed-by:ultra', 'managed-by:ultra'], $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT obj_description(indexname::regclass, 'pg_class')
            FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'accounts' ORDER BY indexname
            SQL));
    }

    /** @param array<string, mixed> $changes @param array<string, mixed> $before */
    #[DataProvider('columnChanges')]
    public function test_alterations_preserve_values_and_apply_types_nullability_and_defaults(
        array $changes,
        ?AlterColumn $expected,
        string $type,
        bool $nullable,
        ?string $default,
        array $before = [],
    ): void {
        $current = new TableDefinition('t', 'scores', [new ColumnDefinition(
            'c',
            ...$before + ['name' => 'score', 'type' => SqlType::fromSql('integer'), 'defaultExpression' => '0'],
        )]);
        $target = new TableDefinition('t', 'scores', [new ColumnDefinition(
            'c',
            ...$changes + ['name' => 'score', 'type' => SqlType::fromSql('integer'), 'defaultExpression' => '0'],
        )]);
        $this->create($current);
        $this->connection->executeStatement('INSERT INTO scores (score) VALUES (0)');
        $operations = new SchemaReconciler()->reconcile(
            new SchemaDefinition([$current]),
            new SchemaDefinition([$target]),
        );
        static::assertEquals(null === $expected ? [] : [$expected], $operations);
        $this->execute($operations);
        static::assertSame(
            ['type' => $type, 'nullable' => $nullable, 'default' => $default],
            $this->connection->fetchAssociative(<<<'SQL'
                SELECT format_type(atttypid, atttypmod) AS type, NOT attnotnull AS nullable, pg_get_expr(adbin, adrelid) AS "default"
                FROM pg_attribute LEFT JOIN pg_attrdef ON attrelid = adrelid AND attnum = adnum
                WHERE attrelid = 'scores'::regclass AND attname = 'score'
                SQL),
        );
        static::assertSame(0, $this->connection->fetchOne('SELECT score FROM scores'));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: AlterColumn|null, 2: string, 3: bool, 4: string|null, 5?: array<string, mixed>}> */
    public static function columnChanges(): iterable
    {
        yield 'unchanged' => [[], null, 'integer', false, '0'];
        yield 'type only' => [
            ['type' => SqlType::fromSql('bigint')],
            new AlterColumn('scores', 'score', type: SqlType::fromSql('bigint')),
            'bigint',
            false,
            '0',
        ];
        yield 'nullable only' => [
            ['nullable' => true],
            new AlterColumn('scores', 'score', nullable: true),
            'integer',
            true,
            '0',
        ];
        yield 'required only' => [
            ['nullable' => false],
            new AlterColumn('scores', 'score', nullable: false),
            'integer',
            false,
            '0',
            ['nullable' => true],
        ];
        yield 'introduce default' => [
            ['defaultExpression' => '42'],
            new AlterColumn('scores', 'score', defaultExpression: '42'),
            'integer',
            false,
            '42',
            ['defaultExpression' => null],
        ];
        yield 'default only' => [
            ['defaultExpression' => '42'],
            new AlterColumn('scores', 'score', defaultExpression: '42'),
            'integer',
            false,
            '42',
        ];
        yield 'drop default only' => [
            ['defaultExpression' => null],
            new AlterColumn('scores', 'score', dropDefault: true),
            'integer',
            false,
            null,
        ];
        yield 'all attributes' => [
            ['type' => SqlType::fromSql('bigint'), 'nullable' => true, 'defaultExpression' => null],
            new AlterColumn('scores', 'score', SqlType::fromSql('bigint'), true, dropDefault: true),
            'bigint',
            true,
            null,
        ];
    }

    public function test_column_statistics_follow_add_change_and_reset_migrations(): void
    {
        $id = new ColumnDefinition('id', type: 'bigint');
        $table = new TableDefinition('journal', columns: [$id]);
        $this->create($table);
        $current = new SchemaDefinition([$table]);
        foreach ([1000, 0, null] as $target) {
            $requested = new SchemaDefinition([new TableDefinition('journal', columns: [
                $id,
                new ColumnDefinition('tags', type: 'text[]', statisticsTarget: $target),
            ])]);
            $this->execute(new SchemaReconciler()->reconcile($current, $requested));
            static::assertSame(
                $target,
                $this->connection->fetchOne(
                    "SELECT attstattarget FROM pg_attribute WHERE attrelid = 'journal'::regclass AND attname = 'tags'",
                ),
            );
            $current = $requested;
        }
    }

    public function test_table_creation_marks_the_table_and_preserves_column_definitions(): void
    {
        $this->connection->executeStatement('CREATE EXTENSION IF NOT EXISTS hstore');
        $this->create(new TableDefinition('events', columns: [
            new ColumnDefinition(
                'sequence',
                type: SqlType::fromSql('BIGINT'),
                nullable: true,
                constraints: ['GENERATED BY DEFAULT AS IDENTITY', 'PRIMARY KEY'],
            ),
            new ColumnDefinition('xid', type: SqlType::fromSql('XID8'), defaultExpression: 'pg_current_xact_id()'),
            new ColumnDefinition('event_type', type: SqlType::fromSql('TEXT')),
            new ColumnDefinition('payload', type: SqlType::fromSql('JSONB')),
            new ColumnDefinition('domain_ids', type: SqlType::fromSql('HSTORE')),
            new ColumnDefinition(
                'recorded_at',
                type: SqlType::fromSql('TIMESTAMPTZ'),
                defaultExpression: 'statement_timestamp()',
            ),
        ]));
        $this->connection->executeStatement(
            "INSERT INTO events(event_type, payload, domain_ids) VALUES ('created', '{\"x\":1}', 'id=>one')",
        );
        static::assertSame(
            [1, 'created', '{"x": 1}', '"id"=>"one"'],
            array_values($this->connection->fetchAssociative(
                'SELECT sequence, event_type, payload::text, domain_ids::text FROM events',
            )),
        );
        static::assertTrue($this->connection->fetchOne(
            'SELECT xid = pg_current_xact_id() AND recorded_at IS NOT NULL FROM events',
        ));
        static::assertSame(
            ['bigint', 'xid8', 'text', 'jsonb', 'hstore', 'timestamp with time zone'],
            $this->connection->fetchFirstColumn(
                "SELECT format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = 'events'::regclass AND attnum > 0 ORDER BY attnum",
            ),
        );
        static::assertSame(
            ['sequence'],
            $this->connection->fetchFirstColumn(
                "SELECT attname FROM pg_attribute WHERE attrelid = 'events'::regclass AND attidentity = 'd'",
            ),
        );
        static::assertSame(
            'p',
            $this->connection->fetchOne(
                "SELECT contype FROM pg_constraint WHERE conrelid = 'events'::regclass AND contype = 'p'",
            ),
        );
        static::assertSame(
            'managed-by:ultra',
            $this->connection->fetchOne("SELECT obj_description('events'::regclass, 'pg_class')"),
        );
        static::assertSame(
            array_fill(0, 6, null),
            $this->connection->fetchFirstColumn(
                "SELECT col_description(attrelid, attnum) FROM pg_attribute WHERE attrelid = 'events'::regclass AND attnum > 0 ORDER BY attnum",
            ),
        );
    }

    #[DataProvider('rawIndexes')]
    public function test_raw_index_statements_are_executable_and_keep_options_and_comments(string $sql): void
    {
        $this->create(new TableDefinition('documents', columns: [new ColumnDefinition(
            'locations',
            type: SqlType::fromSql('jsonb'),
        )]));
        $this->execute([new AddIndex('documents', new IndexDefinition('i', 'gin_idx', rawSql: $sql))]);
        static::assertSame(
            ['access_method' => 'gin', 'options' => '{fastupdate=off}', 'comment' => 'managed-by:ultra'],
            $this->connection->fetchAssociative(<<<'SQL'
                SELECT amname AS access_method, reloptions::text AS options, obj_description(c.oid, 'pg_class') AS comment
                FROM pg_class c JOIN pg_am ON relam = pg_am.oid WHERE relname = 'gin_idx' AND relnamespace = current_schema()::regnamespace
                SQL),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function rawIndexes(): iterable
    {
        yield 'unterminated' => ['CREATE INDEX gin_idx ON documents USING GIN (locations) WITH (fastupdate = off)'];
        yield 'terminated with surrounding whitespace' => [
            " \nCREATE INDEX gin_idx ON documents USING GIN (locations) WITH (fastupdate = off); \n",
        ];
    }
}
