<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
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
                    defaultExpression: "'[1]'::jsonb",
                ),
            ],
            batched: true,
        );
        $row = $fixture->rows->withKey('a');
        $row->insert();
        $row->update(new RowChanges()->appendJsonValue('payload', 2, when: RowCondition::equals('active', false))->set(
            'note',
            'known',
            when: RowCondition::equals('status', "can't"),
        ));
        $expected = ['note' => 'known', 'payload' => [1, 2]];
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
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
