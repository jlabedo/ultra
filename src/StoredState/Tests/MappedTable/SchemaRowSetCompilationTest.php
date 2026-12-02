<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\Codec\ScalarCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SqlType;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class SchemaRowSetCompilationTest extends TestCase
{
    public function test_manually_compiled_row_set_can_create_independent_buffers(): void
    {
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());
        $factory = $adapter->compileRowSet(MappedRowSetsSchema::entries()->table('test.entries'));

        $first = $factory()->withKey(7);
        $first->insert()->setColumn('entry_name', 'Workshop');
        self::assertSame(['entry_name' => 'Workshop'], $first->get(['entry_name']));
        self::assertNull($factory()->withKey(7)->get());
    }

    public function test_dumped_container_uses_physical_names_the_inferred_key_and_all_declared_columns(): void
    {
        $container = self::container(['test.entries']);
        $container->setAlias('test.public_entries', 'test.entries')->setPublic(true);
        $container->compile();

        $class = 'CompiledSchemaRowSetsContainer' . bin2hex(random_bytes(6));
        $php = new PhpDumper($container)->dump(['class' => $class]);
        self::assertStringNotContainsString(SchemaDefinition::class, $php);
        self::assertStringNotContainsString(TableDefinition::class, $php);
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

    public function test_a_temporal_column_cannot_be_a_mapped_key(): void
    {
        $schema = new SchemaDefinition([new TableDefinition(
            'entries',
            columns: [
                new ColumnDefinition('entered_at', type: 'timestamptz'),
            ],
            primaryKey: ['entered_at'],
        )]);
        $adapter = new InMemoryMappedTableAdapter(new InMemoryRowDatabase());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Key column "entered_at" must be mapped to a non-null int or string key.');
        $adapter->compileRowSet($schema->table('entries'));
    }

    #[TestWith(['test.ambiguous_codec', 'Remove codec: to use the default Ultra\\Schema\\Codec\\IntegerCodec'])]
    #[TestWith(['test.explicit_collation', 'Use the database default collation'])]
    public function test_postgres_rejects_unproven_key_identity_during_container_compilation(
        string $table,
        string $correction,
    ): void {
        $container = self::container([$table]);
        $container->register(MappedTableAdapter::class, PostgresMappedTableAdapter::class)->setSynthetic(true);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Cannot guarantee PostgreSQL key identity for "%s.id"', $table));
        $this->expectExceptionMessageMatches('/' . preg_quote($correction, '/') . '/');
        $container->compile();
    }

    public function test_selecting_a_child_also_activates_its_owners_in_the_same_coordinator(): void
    {
        $container = self::container(['test.active_children' => 'test.children']);
        foreach (['test.active_children', 'test.parents', 'test.roots', MappedTableUnitOfWork::class] as $id) {
            $container->setAlias('public.' . $id, $id)->setPublic(true);
        }
        $container->compile();
        $database = new InMemoryRowDatabase();
        $container->set(MappedTableAdapter::class, new InMemoryMappedTableAdapter($database));

        $children = $container->get('public.test.active_children');
        $parents = $container->get('public.test.parents');
        $roots = $container->get('public.test.roots');
        $unit = $container->get('public.' . MappedTableUnitOfWork::class);
        $children->withKey(['root' => 1, 'parent' => 2, 'id' => 3])->insert();
        $parents->withKey(['root' => 1, 'id' => 2])->insert();
        $roots->withKey(1)->insert();
        $database->transactional($unit->flush(...));

        self::assertSame(1, $roots->withKey(1)->get()['id']);
        self::assertSame(1, $parents->rowsForOwner(['root' => 1])[0]->key->value('root'));
        self::assertSame(3, $children->rowsForOwner(['root' => 1, 'parent' => 2])[0]->key->value('id'));
        self::assertFalse($container->has('test.entries'));
    }

    /** @param list<string>|array<string, string> $selections */
    private static function container(array $selections): ContainerBuilder
    {
        $container = new ContainerBuilder();
        new SchemaExtension()->build($container);
        $container->register(MappedRowSetsSchema::class)->setAutoconfigured(true);
        new MappedTableExtension(rowSets: $selections)->build($container);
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
    public static function unsupportedPostgresKeys(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'test.ambiguous_codec',
                columns: [new ColumnDefinition('id', type: 'integer', codec: new ScalarCodec())],
                primaryKey: ['id'],
            ),
            new TableDefinition(
                'test.explicit_collation',
                columns: [new ColumnDefinition('id', type: 'text', constraints: ['COLLATE case_insensitive'])],
                primaryKey: ['id'],
            ),
        ]);
    }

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
            ),
        ]);
    }

    #[DefineSchema]
    public static function ownership(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'test.roots',
                columns: [new ColumnDefinition('id', type: ColumnType::Int32)],
                primaryKey: ['id'],
            ),
            new TableDefinition(
                'test.parents',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Int32),
                    new ColumnDefinition('root', type: ColumnType::Int32),
                ],
                primaryKey: ['root', 'id'],
                foreignKeys: ['root_reference' => new ForeignKeyDefinition('test.roots', ['root' => 'id'])],
                owner: 'root_reference',
            ),
            new TableDefinition(
                'test.children',
                columns: [
                    new ColumnDefinition('root', type: ColumnType::Int32),
                    new ColumnDefinition('parent', type: ColumnType::Int32),
                    new ColumnDefinition('id', type: ColumnType::Int32),
                ],
                primaryKey: ['root', 'parent', 'id'],
                foreignKeys: [
                    'parent_reference' => new ForeignKeyDefinition('test.parents', [
                        'root' => 'root',
                        'parent' => 'id',
                    ]),
                ],
                owner: 'parent_reference',
            ),
        ]);
    }
}
