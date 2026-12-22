<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\BatchedRowSet;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\InMemoryRowSetContainer;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowMapping;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowMappings;
use Ultra\MappedTable\StatementGrouping;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\ScalarCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\PostgresPolicyDefinition;
use Ultra\Schema\RowLevelSecurity;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SqlType;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class SchemaRowSetCompilationTest extends RowSetTestCase
{
    public function test_manual_compilation_requires_an_explicit_mapping(): void
    {
        $table = new TableDefinition(
            'unmapped',
            columns: [new ColumnDefinition('id', type: 'text')],
            primaryKey: ['id'],
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Table "unmapped" requires an explicit');
        new InMemoryMappedTableAdapter(new InMemoryRowDatabase())->compileRowSet($table);
    }

    public function test_an_owner_cannot_acquire_a_mapping_implicitly(): void
    {
        $root = new TableDefinition(
            'test.roots',
            columns: [new ColumnDefinition('id', type: 'integer')],
            primaryKey: ['id'],
        );
        $child = MappedCollectionsSchema::ownership()->table('test.parents');
        $schema = new SchemaDefinition([$root, $child]);
        self::assertSame(['test.parents' => $child], RowMappings::tablesIn($schema));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Table "test.roots" requires an explicit');
        new InMemoryMappedTableAdapter(new InMemoryRowDatabase())->compileRowSet($child, $schema);
    }

    public function test_a_table_cannot_choose_both_write_models(): void
    {
        $table = new TableDefinition('ambiguous', attributes: [new BatchedRowMapping(), new OptimisticRowMapping()]);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Multiple row mappings for table "ambiguous"');
        new InMemoryMappedTableAdapter(new InMemoryRowDatabase())->compileRowSet($table);
    }

    public function test_manually_compiled_row_set_can_create_independent_buffers(): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $factory = $adapter->compileRowSet(MappedRowSetsSchema::entries()->table('test.entries'));

        $first = $factory()->withKey(7);
        $first->insert()->setColumn('entry_name', 'Workshop');
        self::assertSame(['entry_name' => 'Workshop'], $first->get(['entry_name']));
        self::assertNull($factory()->withKey(7)->get());
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function mergeEligibility(): iterable
    {
        $reference = ['source' => new ForeignKeyDefinition('sources', ['units' => 'id'])];
        $constraint = new ColumnDefinition('units', type: 'integer', constraints: ['CHECK (units <> 1)']);
        $partial = new IndexDefinition('qty', columns: ['units'], predicate: 'quantity > 0');
        $raw = new IndexDefinition('qty', rawSql: 'CREATE INDEX qty ON stock ((1 / quantity))');
        yield 'default' => [[], true];
        yield 'ordinary index' => [['indexes' => [new IndexDefinition('qty', columns: ['units'])]], true];
        yield 'immutable scope reference' => [
            [
                'attributes' => [new BatchedRowMapping(scope: ['quantity'])],
                'foreignKeys' => $reference,
            ],
            true,
        ];
        yield 'mutable reference' => [['foreignKeys' => $reference], false];
        yield 'immutable scope reference to the same table' => [
            [
                'attributes' => [new BatchedRowMapping(scope: ['quantity'])],
                'foreignKeys' => ['source' => new ForeignKeyDefinition('stock', ['units' => 'id'])],
            ],
            false,
        ];
        yield 'writable primary key' => [['attributes' => [new BatchedRowMapping(key: ['units'])]], false];
        yield 'column constraint' => [['columns' => [new ColumnDefinition('id', type: 'integer'), $constraint]], false];
        yield 'table constraint' => [['checks' => ['qty' => 'quantity <> 1']], false];
        yield 'unique index' => [['indexes' => [new IndexDefinition('qty', columns: ['units'], unique: true)]], false];
        yield 'raw index' => [['indexes' => [$raw]], false];
        yield 'partial index' => [['indexes' => [$partial]], false];
        yield 'row security' => [['rowLevelSecurity' => RowLevelSecurity::Enabled], false];
        yield 'policy' => [['policies' => ['visible' => new PostgresPolicyDefinition(using: 'quantity > 0')]], false];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('mergeEligibility')]
    public function test_only_merging_projections_assume_independence(array $options, bool $schemaAllowsGrouping): void
    {
        /** @var BatchedRowMapping $mapping */
        $mapping = $options['attributes'][0] ?? new BatchedRowMapping();
        unset($options['attributes']);
        $options += [
            'columns' => [
                new ColumnDefinition('id', type: 'integer'),
                new ColumnDefinition('units', 'quantity', 'integer'),
            ],
            'primaryKey' => ['id'],
        ];
        $merged = [] === $mapping->scope ? StatementGrouping::Independent : StatementGrouping::Consecutive;
        $ordered = $schemaAllowsGrouping ? StatementGrouping::Consecutive : StatementGrouping::Individual;
        foreach ([
            [$mapping, $merged],
            [new BatchedRowMapping(scope: $mapping->scope, key: $mapping->key, mergeWrites: false), $ordered],
            [new OptimisticRowMapping(scope: $mapping->scope, key: $mapping->key), $ordered],
        ] as [$model, $grouping]) {
            $table = new TableDefinition('stock', ...['attributes' => [$model]] + $options);
            $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
            $metadata = $adapter->compileRowSet($table)()->mappingForCoordination();
            self::assertSame($mapping === $model, $metadata->mergeWrites);
            self::assertSame($grouping, $metadata->statementGrouping);
        }
    }

    #[TestWith([true], 'only the final value reaches the index')]
    #[TestWith([false], 'the index checks both assignments')]
    public function test_intermediate_text_index_checks_follow_the_merge_policy(bool $mergeWrites): void
    {
        $fixture = $this->fixture('postgres');
        $fixture->connection()->executeStatement('CREATE INDEX ON ' . $fixture->tableName . ' (status)');
        $fixture->seed(['id' => 'a', 'status' => 'old']);
        $rows = $fixture->adapter->compileRowSet(
            new TableDefinition(
                $fixture->tableName,
                columns: [
                    new ColumnDefinition('id', type: 'text'),
                    new ColumnDefinition('state', 'status', 'text', nullable: true),
                ],
                primaryKey: ['id'],
                indexes: [new IndexDefinition('state_idx', columns: ['state'])],
                attributes: [new BatchedRowMapping(mergeWrites: $mergeWrites)],
            ),
        )();
        $row = $rows->withKey('a');
        $row->update(['status' => base64_encode(random_bytes(4_000))]);
        $row->update(['status' => 'done']);
        if ($mergeWrites) {
            self::assertCount(1, $rows->updatePlan()->ordered);
            $fixture->flush($rows);
            self::assertSame(['status' => 'done'], $fixture->stored('a', ['status']));
            return;
        }
        self::assertCount(2, $rows->updatePlan()->ordered);

        try {
            $fixture->flush($rows);
            self::fail('PostgreSQL must reject the oversized first index entry.');
        } catch (DriverException $exception) {
            self::assertSame('54000', $exception->getSQLState());
            self::assertSame(['status' => 'old'], $fixture->stored('a', ['status']));
        }
    }

    #[TestWith([true], 'declared check')]
    #[TestWith([false], 'external check with merging disabled')]
    public function test_postgres_checks_the_intermediate_total_of_consecutive_updates(bool $declared): void
    {
        $units = new ColumnDefinition('units', type: 'integer');
        $fixture = $this->fixture('postgres', columnTypes: ['units' => $units]);
        $fixture->connection()->executeStatement('ALTER TABLE ' . $fixture->tableName . ' ADD CHECK (units <> 1)');
        $fixture->seed(['id' => 'a', 'units' => 0]);
        $rows = $fixture->adapter->compileRowSet(new TableDefinition(
            $fixture->tableName,
            columns: [new ColumnDefinition('id', type: 'text'), $units],
            primaryKey: ['id'],
            checks: $declared ? ['forbidden' => 'units <> 1'] : [],
            attributes: [new BatchedRowMapping(mergeWrites: false)],
        ))();
        $row = $rows->withKey('a');
        $row->update(['units' => new Increment(1)]);
        $row->update(['units' => new Increment(1)]);

        try {
            $fixture->flush($rows);
            self::fail('PostgreSQL must reject the first update even though the final total would pass.');
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            self::assertSame(['units' => 0], $fixture->stored('a', ['units']));
        }
    }

    public function test_dumped_container_uses_physical_names_the_inferred_key_and_all_declared_columns(): void
    {
        $container = self::container(MappedRowSetsSchema::class);
        $container->setAlias('test.public_entries', 'test.entries')->setPublic(true);
        $container->compile();

        $class = 'CompiledSchemaRowSetsContainer' . bin2hex(random_bytes(6));
        $php = new PhpDumper($container)->dump(['class' => $class]);
        self::assertStringNotContainsString(SchemaDefinition::class, $php);
        self::assertStringNotContainsString(TableDefinition::class, $php);
        self::assertStringNotContainsString(OptimisticRowMapping::class, $php);
        $file = tempnam(sys_get_temp_dir(), 'schema-mapped-table-');
        assert(is_string($file));
        try {
            file_put_contents($file, $php);
            require $file;
        } finally {
            unlink($file);
        }
        $compiled = new $class();
        $compiled->set(MappedTableAdapter::class, new InMemoryMappedTableAdapter(new InMemoryRowDatabase()));

        $rows = $compiled->get('test.public_entries');
        self::assertSame('date', $rows->mappingForCoordination()->columns['entry_note']->sqlType);
        self::assertSame('hstore', $rows->mappingForCoordination()->columns['internal']->sqlType);
        $entry = $rows->withKey(['entry_id' => 7]);
        $entry->insert()->setColumns(['entry_name' => 'Workshop', 'entry_note' => '2026-05-25', 'internal' => 'raw']);
        self::assertSame(['entry_id' => 7], $entry->get([]));
        self::assertSame(
            ['entry_id' => 7, 'entry_name' => 'Workshop', 'entry_note' => '2026-05-25', 'internal' => 'raw'],
            $entry->observe(),
        );
    }

    public function test_a_column_of_an_unknown_sql_type_accepts_raw_values(): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $definition = MappedRowSetsSchema::entries()->table('test.entries');
        $row = $adapter->compileRowSet($definition)()->withKey(7)->insert();
        $row->setColumn('internal', 'raw value');
        self::assertSame(['internal' => 'raw value'], $row->get(['internal']));
    }

    public function test_an_explicit_key_can_address_scoped_rows_without_a_declared_primary_key(): void
    {
        $table = new TableDefinition(
            'entries',
            columns: [
                new ColumnDefinition('code', 'entry_code', ColumnType::Text),
                new ColumnDefinition('tenant', type: ColumnType::Text),
            ],
            attributes: [new OptimisticRowMapping(key: ['code'], scope: ['tenant'])],
        );
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $rows = $adapter->compileRowSet($table)();
        $rows->withKey('a', scope: ['tenant' => 'one'])->insert();

        self::assertSame(
            ['entry_code' => 'a', 'tenant' => 'one'],
            $rows->withKey(['entry_code' => 'a', 'tenant' => 'one'])->get([]),
        );
        self::assertNull($rows->withKey('a', scope: ['tenant' => 'two'])->get([]));
    }

    /** @param list<string> $key */
    #[TestWith([[], 'non-empty'])]
    #[TestWith([['missing'], 'Unknown key column "missing"'])]
    #[TestWith([['code', 'code'], 'distinct'])]
    #[TestWith([['optional'], 'non-null'])]
    #[TestWith([['instant'], 'non-null int or string'])]
    public function test_invalid_explicit_keys_fail_at_compilation(array $key, string $message): void
    {
        $table = new TableDefinition(
            'entries',
            columns: [
                new ColumnDefinition('id', type: 'integer'),
                new ColumnDefinition('code', type: 'text'),
                new ColumnDefinition('optional', type: 'text', nullable: true),
                new ColumnDefinition('instant', type: 'timestamptz'),
            ],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping(key: $key)],
        );
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $adapter->compileRowSet($table);
    }

    public function test_a_timestamp_column_cannot_be_a_mapped_key(): void
    {
        $schema = new SchemaDefinition([new TableDefinition(
            'entries',
            columns: [
                new ColumnDefinition('entered_at', type: 'timestamptz'),
            ],
            primaryKey: ['entered_at'],
            attributes: [new OptimisticRowMapping()],
        )]);
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key column "entered_at" must be mapped to a non-null int or string key.');
        $adapter->compileRowSet($schema->table('entries'));
    }

    #[TestWith([
        AmbiguousCodecSchema::class,
        'test.ambiguous_codec',
        'Remove codec: to use the default Ultra\\Schema\\Codec\\IntegerCodec',
    ])]
    #[TestWith([ExplicitCollationSchema::class, 'test.explicit_collation', 'Use the database default collation'])]
    public function test_postgres_rejects_unproven_key_identity_during_container_compilation(
        string $schema,
        string $table,
        string $correction,
    ): void {
        $container = self::container($schema);
        $container->register(MappedTableAdapter::class, PostgresMappedTableAdapter::class)->setSynthetic(true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Cannot guarantee PostgreSQL key identity for "%s.id"', $table));
        $this->expectExceptionMessageMatches('/' . preg_quote($correction, '/') . '/');
        $container->compile();
    }

    public function test_postgres_checks_the_range_of_a_key_codec_when_its_service_is_bound(): void
    {
        $container = self::container(ServiceKeySchema::class);
        $container->register(MappedTableAdapter::class, PostgresMappedTableAdapter::class)->setSynthetic(true);
        $container->register('test.integer', IntegerCodec::class);
        $container->setAlias('public.records', 'test.records')->setPublic(true);
        $container->compile();
        $container->set(
            MappedTableAdapter::class,
            new PostgresMappedTableAdapter(DriverManager::getConnection(['driver' => 'pdo_pgsql'])),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires the integer range');
        $container->get('public.records');
    }

    public function test_one_buffer_cannot_be_enrolled_in_two_coordinators(): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $rows = $adapter->compileRowSet(
            new TableDefinition(
                'records',
                columns: [new ColumnDefinition('id', type: 'integer')],
                primaryKey: ['id'],
                attributes: [new OptimisticRowMapping()],
            ),
        )();
        new MappedTableUnitOfWork(['records' => $rows], $adapter);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already has a flush coordinator');
        new MappedTableUnitOfWork(['records' => $rows], $adapter);
    }

    public function test_registration_cannot_replace_an_existing_buffer(): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $factory = $adapter->compileRowSet(MappedRowSetsSchema::entries()->table('test.entries'));
        $unit = new MappedTableUnitOfWork(['test.entries' => $factory()], $adapter);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Mapped row set "test.entries" is already registered.');
        $unit->register($factory());
    }

    public function test_manual_assembly_selects_mapped_tables_and_their_owners_only(): void
    {
        $schema = MappedCollectionsSchema::ownership();
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $rows = [];
        foreach (RowMappings::tablesIn($schema) as $id => $table) {
            $rows[$id] = $adapter->compileRowSet($table, schema: $schema)();
        }
        new MappedTableUnitOfWork($rows, $adapter);

        self::assertEqualsCanonicalizing(
            ['test.roots', 'test.parents', 'test.children', 'test.counters'],
            array_keys($rows),
        );

        $container = new InMemoryRowSetContainer($rows);
        self::assertTrue($container->has('test.children'));
        self::assertSame($rows['test.children'], $container->get('test.children'));
        self::assertFalse($container->has('test.entries'));
        $this->expectException(NotFoundExceptionInterface::class);
        $container->get('test.entries');
    }

    public function test_symfony_discovers_the_row_set_and_its_owners_in_the_same_coordinator(): void
    {
        [$container, $database] = self::compiledCollections();
        $children = $container->get('public.test.children');
        $parents = $container->get('public.test.parents');
        $roots = $container->get('public.test.roots');
        $unit = $container->get('public.' . MappedTableUnitOfWork::class);
        self::assertInstanceOf(BatchedRowSet::class, $children);
        self::assertInstanceOf(OptimisticRowSet::class, $parents);
        $children->withKey(['root' => 1, 'parent' => 2, 'id' => 3])->insertIfAbsent(['child_id' => 7]);
        $parents->withKey(['root' => 1, 'id' => 2])->insert();
        $roots->withKey(1)->insert();
        $database->transactional($unit->flush(...));

        self::assertSame(1, $roots->withKey(1)->get()['id']);
        self::assertSame(1, $parents->rowsForOwner(['root' => 1])[0]->key->value('root'));
        self::assertSame(3, $children->rowsForOwner(['root' => 1, 'parent' => 2])[0]->key->value('id'));
        self::assertFalse($container->has('test.entries'));
    }

    public function test_symfony_keeps_immutable_owner_references_eligible_for_merging(): void
    {
        [$container] = self::compiledCollections();
        $counters = $container->get('public.test.counters');
        self::assertSame(StatementGrouping::Independent, $counters->mappingForCoordination()->statementGrouping);
        $row = $counters->withKey(['root_id' => 1, 'id' => 2]);
        $row->update(['units' => new Increment(1)]);
        $row->update(['units' => new Increment(1)]);

        self::assertCount(1, $counters->updatePlan()->rowUpdates);
        self::assertSame(['units' => 2], $counters->updatePlan()->rowUpdates[0]->increments);
        self::assertTrue($container->get('public.test.children')->mappingForCoordination()->mergeWrites);
    }

    public function test_an_uninitialized_child_still_protects_its_parent_from_replacement(): void
    {
        [$container, $database] = self::compiledCollections();
        $unit = $container->get('public.' . MappedTableUnitOfWork::class);
        $container->get('public.test.roots')->withKey(1)->delete()->insert();
        self::assertFalse($container->initialized('public.test.parents'));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot replace a row of referenced table');
        $database->transactional($unit->flush(...));
    }

    public function test_symfony_enables_absence_checks_only_for_the_declared_table(): void
    {
        [$container, $database] = self::compiledCollections();
        $unit = $container->get('public.' . MappedTableUnitOfWork::class);

        $container->get('public.test.parents')->withKey(['root' => 1, 'id' => 2])->expectAbsent();
        self::assertTrue($unit->hasPendingChanges());
        $database->transactional($unit->flush(...));
        self::assertFalse($unit->hasPendingChanges());
        $unit->clear();
        self::assertFalse($container->initialized('public.test.roots'));
        self::assertFalse($container->initialized('public.test.children'));

        $container->get('public.test.roots')->withKey(1)->expectAbsent();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('test.roots');
        $database->transactional($unit->flush(...));
    }

    public function test_discovery_rejects_two_activations_of_the_same_table_in_one_coordinator(): void
    {
        $container = self::container(MappedRowSetsSchema::class);
        $container->register(DuplicateEntryRowSet::class)->setAutoconfigured(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Multiple row mappings for table "test.entries".');
        $container->compile();
    }

    public function test_manual_compilation_never_silently_discards_a_positional_scope(): void
    {
        $table = MappedRowSetsSchema::entries()->table('test.entries');
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\ArgumentCountError::class);
        $this->expectExceptionMessage('RowMapping');
        $adapter->compileRowSet($table, null, false, ['entry_name']);
    }

    public function test_manual_compilation_rejects_duplicate_mappings_across_fragments(): void
    {
        $schema = SchemaDefinition::merge(MappedRowSetsSchema::entries(), DuplicateEntryRowSet::definition());
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Multiple row mappings for table "test.entries".');
        $adapter->compileRowSet($schema->table('test.entries'));
    }

    public function test_collection_ownership_requires_a_single_source(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Choose a foreign-key owner or owner columns');
        new OptimisticRowMapping(owner: 'parent', ownerColumns: ['parent_id']);
    }

    public function test_an_unknown_owner_is_rejected_by_the_mapping_consumer(): void
    {
        $table = new TableDefinition(
            'items',
            columns: [new ColumnDefinition('id', type: 'text')],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping(owner: 'parent')],
        );
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown owner foreign key "parent" on schema table "items".');
        $adapter->compileRowSet($table);
    }

    /** @return array{ContainerBuilder, InMemoryRowDatabase} */
    private static function compiledCollections(): array
    {
        $container = self::container(MappedCollectionsSchema::class);
        foreach ([
            'test.children',
            'test.counters',
            'test.parents',
            'test.roots',
            MappedTableUnitOfWork::class,
        ] as $id) {
            $container->setAlias('public.' . $id, $id)->setPublic(true);
        }
        $container->compile();
        $database = new InMemoryRowDatabase();
        $container->set(MappedTableAdapter::class, new InMemoryMappedTableAdapter($database));

        return [$container, $database];
    }

    /** @param class-string $schema */
    private static function container(string $schema): ContainerBuilder
    {
        $container = new ContainerBuilder();
        new SchemaExtension()->build($container);
        $container->register($schema)->setAutoconfigured(true);
        new MappedTableExtension()->build($container);
        $container
            ->register(MappedTableAdapter::class, InMemoryMappedTableAdapter::class)
            ->setSynthetic(true)
            ->setPublic(true);

        return $container;
    }
}

final class MappedRowSetsSchema
{
    #[DefineSchema]
    public static function entries(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'test.entries',
                'physical_entries',
                [
                    new ColumnDefinition('id', 'entry_id', ColumnType::Int32),
                    new ColumnDefinition('name', 'entry_name', ColumnType::Text),
                    new ColumnDefinition('note', 'entry_note', SqlType::fromSql('date'), nullable: true),
                    new ColumnDefinition('internal', type: SqlType::fromSql('hstore')),
                ],
                primaryKey: ['id'],
                attributes: [new \stdClass(), new OptimisticRowMapping()],
            ),
        ]);
    }
}

final class MappedCollectionsSchema
{
    #[DefineSchema]
    public static function ownership(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition('test.entries', attributes: [new \stdClass()]),
            new TableDefinition(
                'test.roots',
                columns: [new ColumnDefinition('id', type: ColumnType::Int32)],
                primaryKey: ['id'],
                attributes: [new OptimisticRowMapping()],
            ),
            new TableDefinition(
                'test.parents',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Int32),
                    new ColumnDefinition('root', type: ColumnType::Int32),
                ],
                primaryKey: ['root', 'id'],
                foreignKeys: ['root_reference' => new ForeignKeyDefinition('test.roots', ['root' => 'id'])],
                attributes: [new OptimisticRowMapping(owner: 'root_reference', protectAbsentKeys: true)],
            ),
            new TableDefinition(
                'test.children',
                columns: [
                    new ColumnDefinition('root', type: ColumnType::Int32),
                    new ColumnDefinition('parent', type: ColumnType::Int32),
                    new ColumnDefinition('child_id', type: ColumnType::Int32),
                    new ColumnDefinition('id', type: ColumnType::Int32),
                ],
                primaryKey: ['child_id'],
                foreignKeys: [
                    'parent_reference' => new ForeignKeyDefinition('test.parents', [
                        'root' => 'root',
                        'parent' => 'id',
                    ]),
                ],
                attributes: [new BatchedRowMapping(owner: 'parent_reference', key: ['root', 'parent', 'id'])],
            ),
            new TableDefinition(
                'test.counters',
                columns: [
                    new ColumnDefinition('root', 'root_id', ColumnType::Int32),
                    new ColumnDefinition('id', type: ColumnType::Int32),
                    new ColumnDefinition('units', type: ColumnType::Int32),
                ],
                primaryKey: ['root', 'id'],
                foreignKeys: ['root_reference' => new ForeignKeyDefinition('test.roots', ['root' => 'id'])],
                attributes: [new BatchedRowMapping(owner: 'root_reference')],
            ),
        ]);
    }
}

final class ServiceKeySchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(
            'test.records',
            columns: [new ColumnDefinition('id', type: 'integer', codec: 'test.integer')],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping()],
        )]);
    }
}

final class AmbiguousCodecSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(
            'test.ambiguous_codec',
            columns: [new ColumnDefinition('id', type: 'integer', codec: new ScalarCodec())],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping()],
        )]);
    }
}

final class ExplicitCollationSchema
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition(
            'test.explicit_collation',
            columns: [new ColumnDefinition('id', type: 'text', constraints: ['COLLATE case_insensitive'])],
            primaryKey: ['id'],
            attributes: [new OptimisticRowMapping()],
        )]);
    }
}

final class DuplicateEntryRowSet
{
    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([new TableDefinition('test.entries', attributes: [new OptimisticRowMapping()])]);
    }
}
