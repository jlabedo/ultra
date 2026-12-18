<?php

declare(strict_types=1);

namespace Ultra\Schema\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\IndexDefinition;
use Ultra\Schema\Migration\SchemaDefinitionData;
use Ultra\Schema\PolicyCommand;
use Ultra\Schema\PostgresPolicyDefinition;
use Ultra\Schema\RowLevelSecurity;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;
use Ultra\Schema\SqlType;
use Ultra\Schema\TableDefinition;

/** @internal */
#[CoversClass(SchemaDefinition::class)]
#[CoversClass(TableDefinition::class)]
#[CoversClass(ColumnDefinition::class)]
#[CoversClass(IndexDefinition::class)]
#[CoversClass(PostgresPolicyDefinition::class)]
final class DefinitionCompositionTest extends TestCase
{
    public function test_fragments_preserve_mapping_declarations_without_changing_the_migration(): void
    {
        $columns = [
            new ColumnDefinition('owner_id', type: 'text'),
            new ColumnDefinition('id', type: 'text'),
            new ColumnDefinition('value', type: 'text'),
        ];
        $physical = new SchemaDefinition([new TableDefinition(
            'entries',
            columns: $columns,
            primaryKey: ['owner_id', 'id'],
        )]);
        $codec = new TextCodec(maxLength: 80);
        $first = new \ArrayObject();
        $second = new \ArrayObject();
        $other = static fn(): string => 'unrelated';
        $runtime = new SchemaDefinition([new TableDefinition(
            'entries',
            columns: [new ColumnDefinition('value', type: 'text', codec: $codec)],
            attributes: [$first, $other],
        )]);

        $additional = new SchemaDefinition([new TableDefinition('entries', attributes: [$second])]);
        $merged = SchemaDefinition::merge($physical, $runtime, $additional, $runtime);

        self::assertSame($codec, $merged->table('entries')->columnsById()['value']->codec);
        $table = $merged->table('entries');
        self::assertSame([$first, $other, $second, $first, $other], $table->attributes);
        self::assertSame([$first, $second, $first], $table->attributesOf(\Traversable::class));
        self::assertSame([], $table->attributesOf(\DateTimeImmutable::class));
        self::assertSame([], new SchemaReconciler()->reconcile($physical, $merged));
        self::assertSame(
            json_encode(SchemaDefinitionData::encode($physical), JSON_THROW_ON_ERROR),
            json_encode(SchemaDefinitionData::encode($merged), JSON_THROW_ON_ERROR),
        );
    }

    #[TestWith([['mapping' => new \stdClass()]])]
    #[TestWith([['mapping']])]
    public function test_table_attributes_require_a_list_of_objects(array $attributes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Table attributes must be a list of objects.');
        new TableDefinition('entries', attributes: $attributes);
    }

    public function test_fragments_reject_conflicting_codec_service_ids(): void
    {
        $fragment =
            static fn(string $codec): SchemaDefinition => new SchemaDefinition([new TableDefinition('entries', columns: [new ColumnDefinition(
                'value',
                type: 'text',
                codec: $codec,
            )])]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting codec for column "value" in table "entries".');
        SchemaDefinition::merge($fragment('01'), $fragment('1'));
    }

    #[DataProvider('nameOrders')]
    public function test_fragments_combine_by_identity_and_keep_explicit_names(bool $explicitFirst): void
    {
        $implicit = new SchemaDefinition([new TableDefinition(
            'users',
            columns: [
                new ColumnDefinition('id', type: SqlType::fromSql('uuid')),
                new ColumnDefinition(
                    'email',
                    type: SqlType::fromSql('text'),
                    nullable: true,
                    defaultExpression: "'unknown'",
                    constraints: ['UNIQUE'],
                ),
                new ColumnDefinition('status', type: SqlType::fromSql('text')),
            ],
            indexes: [new IndexDefinition('lookup', columns: ['email']), new IndexDefinition('ids', columns: ['id'])],
        )]);
        $explicit = new SchemaDefinition([new TableDefinition(
            'users',
            'app_users',
            [
                new ColumnDefinition(
                    'email',
                    'address',
                    SqlType::fromSql('text'),
                    nullable: true,
                    defaultExpression: "'unknown'",
                    constraints: ['UNIQUE'],
                ),
            ],
            [new IndexDefinition('lookup', 'email_lookup', ['email'])],
        )]);
        $implicit = $implicit->mergedWith($implicit);
        $explicit = $explicit->mergedWith($explicit);
        $merged = $explicitFirst ? $explicit->mergedWith($implicit) : SchemaDefinition::merge($implicit, $explicit);
        $table = $merged->tablesById()['users'];

        static::assertCount(1, $merged->tables);
        static::assertIsList($merged->tables);
        static::assertIsList($table->columns);
        static::assertIsList($table->indexes);
        static::assertSame('app_users', $table->name);
        static::assertTrue($table->hasExplicitName);
        static::assertSame(
            $explicitFirst ? ['email', 'id', 'status'] : ['id', 'email', 'status'],
            array_keys($table->columnsById()),
        );
        static::assertSame(['lookup', 'ids'], array_keys($table->indexesById()));
        static::assertEquals($explicit->tables[0]->columns[0], $table->columnsById()['email']);
        static::assertEquals($explicit->tables[0]->indexes[0], $table->indexesById()['lookup']);
        static::assertSame('id', $table->columnsById()['id']->name);
        static::assertSame('ids', $table->indexesById()['ids']->name);
        static::assertSame([], new SchemaReconciler()->reconcile($merged, $merged));
    }

    /** @return iterable<string, array{bool}> */
    public static function nameOrders(): iterable
    {
        yield 'implicit then explicit' => [false];
        yield 'explicit then implicit' => [true];
    }

    #[DataProvider('nameOrders')]
    public function test_fragments_compose_policies_independently_of_activation(bool $explicitFirst): void
    {
        $left = new SchemaDefinition([new TableDefinition('documents', policies: [
            'owners' => new PostgresPolicyDefinition(roles: ['writer', 'reader'], using: 'true'),
            'insert' => new PostgresPolicyDefinition(command: PolicyCommand::Insert, withCheck: 'true'),
        ])]);
        $right = new SchemaDefinition([new TableDefinition(
            'documents',
            rowLevelSecurity: RowLevelSecurity::Enabled,
            policies: [
                'owners' => new PostgresPolicyDefinition(roles: ['reader', 'writer'], using: 'true'),
                'delete' => new PostgresPolicyDefinition(command: PolicyCommand::Delete, using: 'false'),
            ],
        )]);

        $merged = $explicitFirst ? SchemaDefinition::merge($right, $left) : SchemaDefinition::merge($left, $right);
        self::assertSame(RowLevelSecurity::Enabled, $merged->tables[0]->rowLevelSecurity);
        self::assertEqualsCanonicalizing(['owners', 'insert', 'delete'], array_keys($merged->tables[0]->policies));
    }

    #[DataProvider('policyConflicts')]
    public function test_conflicting_policy_definitions_or_activation_are_rejected(
        TableDefinition $other,
        string $message,
    ): void {
        $original = new TableDefinition('documents', rowLevelSecurity: RowLevelSecurity::Enabled, policies: [
            'owners' => new PostgresPolicyDefinition(using: 'true'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        SchemaDefinition::merge(new SchemaDefinition([$original]), new SchemaDefinition([$other]));
    }

    /** @return iterable<string, array{TableDefinition, string}> */
    public static function policyConflicts(): iterable
    {
        yield 'policy expression' => [
            new TableDefinition('documents', policies: ['owners' => new PostgresPolicyDefinition(using: 'false')]),
            'Conflicting policy "owners" for table "documents".',
        ];
        yield 'explicit activation' => [
            new TableDefinition('documents', rowLevelSecurity: RowLevelSecurity::Disabled),
            'Conflicting row-level security for table "documents".',
        ];
    }

    #[DataProvider('invalidPolicyExpressions')]
    public function test_policy_expressions_must_be_valid_for_the_command(
        PolicyCommand $command,
        ?string $using,
        ?string $withCheck,
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        new PostgresPolicyDefinition(command: $command, using: $using, withCheck: $withCheck);
    }

    /** @return iterable<string, array{PolicyCommand, ?string, ?string}> */
    public static function invalidPolicyExpressions(): iterable
    {
        yield 'insert with USING' => [PolicyCommand::Insert, 'true', null];
        yield 'select with WITH CHECK' => [PolicyCommand::Select, null, 'true'];
        yield 'delete with WITH CHECK' => [PolicyCommand::Delete, null, 'true'];
        yield 'blank expression' => [PolicyCommand::Update, ' ', null];
    }

    #[DataProvider('duplicates')]
    public function test_duplicate_identities_and_names_are_rejected(string $kind, string $key): void
    {
        $id = 'id' === $key ? 'same' : 'other';
        $name = 'name' === $key ? 'same' : 'other';
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Duplicate ' . $kind . ' ' . $key . ' "same"' . ('table' === $kind ? '.' : ' in table "users".'),
        );
        match ($kind) {
            'table' => new SchemaDefinition([new TableDefinition('same', 'same'), new TableDefinition($id, $name)]),
            'column' => new TableDefinition('t', 'users', [
                new ColumnDefinition('same', 'same', SqlType::fromSql('text')),
                new ColumnDefinition($id, $name, SqlType::fromSql('text')),
            ]),
            'index' => new TableDefinition('t', 'users', indexes: [
                new IndexDefinition('same', 'same'),
                new IndexDefinition($id, $name),
            ]),
        };
    }

    /** @return iterable<string, array{string, string}> */
    public static function duplicates(): iterable
    {
        foreach (['table', 'column', 'index'] as $kind) {
            foreach (['id', 'name'] as $key) {
                yield $kind . ' ' . $key => [$kind, $key];
            }
        }
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('conflicts')]
    public function test_conflicting_fragments_cannot_silently_replace_definitions(string $kind, array $changes): void
    {
        $left = match ($kind) {
            'table' => new TableDefinition('t', 'users'),
            'column' => new TableDefinition('t', columns: [new ColumnDefinition(
                'c',
                'value',
                SqlType::fromSql('text'),
            )]),
            'index' => new TableDefinition('t', indexes: [new IndexDefinition('i', 'lookup', ['value'])]),
        };
        $right = match ($kind) {
            'table' => new TableDefinition('t', ...$changes),
            'column' => new TableDefinition('t', columns: [new ColumnDefinition(
                'c',
                ...$changes + ['name' => 'value', 'type' => SqlType::fromSql('text')],
            )]),
            'index' => new TableDefinition('t', indexes: [new IndexDefinition(
                'i',
                ...$changes + ['name' => 'lookup', 'columns' => ['value']],
            )]),
        };
        $nameConflict = isset($changes['name']);
        $id = match ($kind) {
            'table' => 't',
            'column' => 'c',
            'index' => 'i',
        };
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            $nameConflict ? sprintf('Conflicting %s name for "%s": "%s" and "other".', $kind, $id, match ($kind) {
                    'table' => 'users',
                    'column' => 'value',
                    'index' => 'lookup',
                }) : sprintf('Conflicting %s definition for "%s" in table "t".', $kind, $id),
        );
        SchemaDefinition::merge(new SchemaDefinition([$left]), new SchemaDefinition([$right]));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function conflicts(): iterable
    {
        foreach (['table', 'column', 'index'] as $kind) {
            yield $kind . ' name' => [$kind, ['name' => 'other']];
        }
        foreach ([
            'type' => SqlType::fromSql('uuid'),
            'nullable' => true,
            'defaultExpression' => 'now()',
            'constraints' => ['UNIQUE'],
        ] as $key => $value) {
            yield 'column ' . $key => ['column', [$key => $value]];
        }
        foreach ([
            'columns' => ['other'],
            'unique' => true,
            'rawSql' => 'CREATE INDEX lookup ON users(value)',
        ] as $key => $value) {
            yield 'index ' . $key => ['index', [$key => $value]];
        }
    }

    public function test_columns_require_an_explicit_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Column "value" must define a type.');
        new ColumnDefinition('value');
    }

    public function test_fragments_cannot_replace_a_named_check_with_a_different_expression(): void
    {
        $left = new SchemaDefinition([new TableDefinition('limits', checks: ['valid' => 'value > 0'])]);
        $right = new SchemaDefinition([new TableDefinition('limits', checks: ['valid' => 'value >= 0'])]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Conflicting check "valid" for table "limits".');
        SchemaDefinition::merge($left, $right);
    }
}
