<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\AddJsonValueIfAbsent;
use Ultra\MappedTable\Column;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class BatchedInsertCandidateTest extends RowSetTestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function candidates(): iterable
    {
        foreach (self::backends() as [$backend]) {
            foreach (['insert', 'insertIfAbsent', 'upsert'] as $method) {
                yield "$backend $method absent" => [$backend, $method, false];
                yield "$backend $method existing" => [$backend, $method, true];
            }
        }
    }

    #[DataProvider('candidates')]
    public function test_missing_required_column_fails_before_conflict_handling(
        string $backend,
        string $method,
        bool $exists,
    ): void {
        $fixture = $this->stock($backend);
        if ($exists) {
            $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 2]);
        }

        $fixture->rows->withKey('a')->{$method}(['units' => 1]);

        $this->expectException(
            'postgres' === $backend ? NotNullConstraintViolationException::class : \LogicException::class,
        );
        $this->expectExceptionMessage('event_count');
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_a_cancelled_insert_never_reaches_the_required_column_check(string $backend): void
    {
        $fixture = $this->stock($backend);
        $row = $fixture->rows->withKey('a');
        $row->insert(['units' => 1]);
        $row->delete();
        static::assertFalse($fixture->rows->hasPendingChanges());
        $fixture->flush();
        static::assertFalse($fixture->stored('a'));
    }

    #[DataProvider('backends')]
    public function test_later_instructions_read_typed_constant_defaults_including_escaped_text_and_json(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'status' => new ColumnDefinition('status', type: ColumnType::Text, defaultExpression: "'can''t'"),
                'active' => new ColumnDefinition('active', type: ColumnType::Boolean, defaultExpression: 'FALSE'),
                'payload' => new ColumnDefinition(
                    'payload',
                    type: ColumnType::Jsonb,
                    nullable: true,
                    defaultExpression: "'[1]'::jsonb",
                ),
            ],
            batched: true,
        );
        $rows = $fixture->rows;
        $rows->withKey('stored')->insert(['active' => true, 'status' => 'old', 'note' => 'keep', 'payload' => [3]]);
        $fixture->flush();
        $changes = new RowChanges()->appendJsonValue('payload', 2, when: RowCondition::equals('active', false))->set(
            'note',
            'known',
            when: RowCondition::equals('status', "can't"),
        );
        $strict = $rows->withKey('strict');
        $strict->insert();
        $strict->update($changes);
        foreach (['new' => [], 'stored' => [], 'explicit' => ['payload' => null]] as $id => $initial) {
            $row = $rows->withKey($id);
            $row->insertIfAbsent($initial);
            $row->update($changes);
        }

        $created = ['note' => 'known', 'payload' => [1, 2]];
        $expected = [
            'strict' => $created,
            'new' => $created,
            'stored' => ['note' => 'keep', 'payload' => [3]],
            'explicit' => ['note' => 'known', 'payload' => [2]],
        ];
        $columns = ['note', 'payload'];
        static::assertCount(4, $rows->updatePlan()->ordered);
        static::assertSame(array_values($expected), $rows->getMany(array_keys($expected), $columns));
        $fixture->flush();
        foreach ($expected as $id => $values) {
            static::assertSame($values, $fixture->stored($id, $columns));
        }
    }

    #[DataProvider('backends')]
    public function test_a_default_applies_only_to_creation_when_folding_a_later_increment(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: ['units' => new ColumnDefinition('units', type: ColumnType::Int32, defaultExpression: '7')],
            batched: true,
        );
        $fixture->seed(['id' => 'stored', 'units' => 20]);
        $fixture->rows->withKey('strict')->insert();
        $fixture->rows->withKey('strict')->update(['units' => new Increment(3)]);
        foreach (['new', 'stored'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->insertIfAbsent();
            $row->update(['units' => new Increment(3)]);
        }

        static::assertCount(3, $fixture->rows->updatePlan()->ordered);
        $expected = [['units' => 10], ['units' => 10], ['units' => 23]];
        $ids = ['strict', 'new', 'stored'];
        static::assertSame($expected, $fixture->rows->getMany($ids, ['units']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($ids, ['units']));
    }

    public function test_an_add_compares_the_exact_jsonb_default_in_postgres(): void
    {
        $fixture = $this->fixture(
            'postgres',
            columnTypes: [
                'payload' => new ColumnDefinition(
                    'payload',
                    type: ColumnType::Jsonb,
                    defaultExpression: "'[1.0000000000000001]'::jsonb",
                ),
            ],
            batched: true,
        );
        $row = $fixture->rows->withKey('a');
        $row->insert();
        $row->update(['payload' => new AddJsonValueIfAbsent(1)]);
        $fixture->flush();

        static::assertInstanceOf(Connection::class, $fixture->storage);
        $sql = "SELECT payload = '[1.0000000000000001, 1]'::jsonb FROM " . $fixture->tableName;
        static::assertTrue($fixture->storage->fetchOne($sql));
    }

    public function test_a_text_copy_reads_the_result_of_a_jsonb_cast_in_postgres(): void
    {
        $fixture = $this->fixture(
            'postgres',
            columnTypes: [
                'status' => new ColumnDefinition(
                    'status',
                    type: ColumnType::Text,
                    defaultExpression: "'{\"n\":1}'::jsonb",
                ),
            ],
            batched: true,
        );
        $row = $fixture->rows->withKey('a');
        $row->insert();
        $row->update(['note' => Column::ref('status')]);
        $fixture->flush();

        $stored = $fixture->stored('a', ['status', 'note']);
        static::assertIsArray($stored);
        static::assertSame($stored['status'], $stored['note']);
    }

    #[DataProvider('backends')]
    public function test_required_columns_can_use_insert_only_values_and_declared_defaults(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'status' => new ColumnDefinition('status', type: ColumnType::Text),
                'units' => new ColumnDefinition('units', type: ColumnType::Int32, defaultExpression: '7'),
            ],
            batched: true,
        );

        $fixture->rows->withKey('a')->upsert(['note' => 'first'], onInsert: ['status' => 'created']);
        $fixture->rows->withKey('a')->upsert(['note' => 'second'], onInsert: ['status' => 'ignored']);
        $fixture->flush();

        static::assertSame(
            ['status' => 'created', 'note' => 'second', 'units' => 7],
            $fixture->stored('a', ['status', 'note', 'units']),
        );
    }
}
