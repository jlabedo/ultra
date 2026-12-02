<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\Codec\IntegerCodec;
use Ultra\MappedTable\Codec\TextCodec;
use Ultra\MappedTable\MappedRowSetDefinition;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class WriteSemanticsTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_conditions_use_earlier_writes_to_other_columns(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'changed', 'status' => 'queued', 'units' => 2, 'event_count' => 0, 'active' => null]);
        $fixture->seed(['id' => 'untouched', 'status' => 'queued', 'units' => 2, 'event_count' => 0, 'active' => null]);
        $rows = $fixture->rows;
        $changed = $rows
            ->withKey('changed')
            ->setColumn('status', 'draft')
            ->incrementColumn('units', 1, when: RowCondition::equals('status', 'draft'))
            ->setColumn('active', true, when: RowCondition::atLeast('units', 3))
            ->setColumn('status', 'ready');
        $rows
            ->withKey('untouched')
            ->incrementColumn('units', 1, when: RowCondition::equals('status', 'draft'))
            ->setColumn('active', true, when: RowCondition::atLeast('units', 3));

        static::assertSame(['active' => true], $changed->get(['active']));
        static::assertSame(['active' => null], $fixture->stored('changed', ['active']));
        $fixture->flush();

        static::assertSame(
            ['status' => 'ready', 'units' => 3, 'active' => true],
            $fixture->stored('changed', ['status', 'units', 'active']),
        );
        static::assertSame(
            ['status' => 'queued', 'units' => 2, 'active' => null],
            $fixture->stored('untouched', ['status', 'units', 'active']),
        );
    }

    #[DataProvider('backends')]
    public function test_unobserved_conditions_use_the_stored_row_at_flush(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'status' => 'queued', 'units' => 2, 'event_count' => 0]);
        $row = $fixture
            ->rows
            ->withKey('row')
            ->incrementColumn('units', 1, when: RowCondition::equals('status', 'draft'))
            ->incrementColumn('units', 2);
        static::assertSame(['units' => 4], $row->get(['units']));

        $fixture->seed(['id' => 'row', 'status' => 'draft', 'units' => 10, 'event_count' => 0]);
        $fixture->flush();

        static::assertSame(['units' => 13], $fixture->stored('row', ['units']));
    }

    public function test_postgres_flushes_a_chain_of_eleven_increments_conditioned_on_their_own_column(): void
    {
        $fixture = $this->stock('postgres');
        $fixture->seed(['id' => 'row', 'units' => 0, 'event_count' => 0]);
        $row = $fixture->rows->withKey('row');
        for ($minimum = 0; $minimum < 11; ++$minimum) {
            $row->incrementColumn('units', 1, when: RowCondition::atLeast('units', $minimum));
        }

        $fixture->flush();

        static::assertSame(['units' => 11], $fixture->stored('row', ['units']));
    }

    #[DataProvider('backends')]
    public function test_an_unused_branch_does_not_evaluate_its_shared_increment(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 2_147_483_647, 'event_count' => 0, 'status' => 'reset']);
        $reset = RowCondition::equals('status', 'reset');
        $fixture
            ->rows
            ->withKey('row')
            ->incrementColumn('units', 1, when: $reset)
            ->incrementColumn('units', 1, when: RowCondition::atLeast('units', 0))
            ->setColumn('units', 0, when: $reset);

        $fixture->flush();

        static::assertSame(['units' => 0], $fixture->stored('row', ['units']));
    }

    #[DataProvider('backends')]
    public function test_increments_accumulate_on_the_current_row_or_initialize_an_upsert(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'existing', 'units' => 10, 'event_count' => 2, 'note' => 'keep']);
        $rows->withKey('existing')->upsert()->incrementColumn('units', 5)->incrementColumn('event_count', 1);
        $rows->withKey('existing')->incrementColumn('units', -2)->incrementColumn('event_count', 1);
        $rows->withKey('new')->upsert()->incrementColumn('units', -4)->incrementColumn('event_count', 2);
        $rows->withKey('new')->incrementColumn('units', 4);
        $fixture->seed(['id' => 'existing', 'units' => 30, 'event_count' => 4, 'note' => 'keep']);

        $fixture->flush();

        static::assertSame(
            ['units' => 33, 'event_count' => 6, 'note' => 'keep'],
            $fixture->stored('existing', ['units', 'event_count', 'note']),
        );
        static::assertSame(['units' => 0, 'event_count' => 2], $fixture->stored('new', ['units', 'event_count']));
        static::assertFalse($rows->hasPendingChanges());
    }

    #[DataProvider('backends')]
    public function test_increments_without_creation_apply_to_existing_rows_and_fail_on_a_missing_row(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a-present', 'units' => -2_147_483_648, 'event_count' => 0]);
        $fixture->rows->withKey('a-present')->incrementColumn('units', 4_294_967_295);
        $fixture->flush();
        static::assertSame(['units' => 2_147_483_647], $fixture->stored('a-present', ['units']));

        $fixture->rows->withKey('a-present')->incrementColumn('units', -2);
        $fixture->rows->withKey('b-missing')->incrementColumn('units', 0);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['units' => 2_147_483_647], $fixture->stored('a-present', ['units']));
            static::assertFalse($fixture->stored('b-missing', ['units']));
        }
    }

    #[DataProvider('backends')]
    public function test_deletion_discards_increments_and_replacement_starts_at_zero(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 40, 'event_count' => 7]);
        $fixture
            ->rows
            ->withKey('row')
            ->incrementColumn('units', 3)
            ->delete()
            ->upsert()
            ->incrementColumn('units', -5)
            ->incrementColumn('event_count', 1);
        $fixture->rows->withKey('cancelled')->insert()->incrementColumn('units', 9)->delete();
        $fixture->flush();

        static::assertSame(['units' => -5, 'event_count' => 1], $fixture->stored('row', ['units', 'event_count']));
        static::assertFalse($fixture->stored('cancelled', ['units']));
    }

    public function test_increment_rejects_keys_nullable_untyped_and_non_integer_columns(): void
    {
        $fixture = $this->fixture();
        $integer = new IntegerCodec();
        $definition = new MappedRowSetDefinition(
            $fixture->tableName,
            ['id', 'nullable', 'untyped', 'integer', 'text'],
            ['id'],
            codecs: ['id' => $integer, 'nullable' => $integer, 'integer' => $integer, 'text' => new TextCodec()],
            nullable: ['nullable'],
        );
        $rows = $fixture->adapter->compileRowSet($definition)();
        foreach (['id', 'nullable', 'untyped', 'text', 'missing'] as $column) {
            try {
                $rows->withKey(1)->incrementColumn($column, 1);
                static::fail('Expected increment to reject ' . $column);
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }

        $unknownNullability = new MappedRowSetDefinition(
            'unknown_nullability',
            ['id', 'integer'],
            ['id'],
            codecs: ['integer' => $integer],
        );
        $rows = $fixture->adapter->compileRowSet($unknownNullability)();
        $this->expectException(\InvalidArgumentException::class);
        $rows->withKey(1)->incrementColumn('integer', 1);
    }

    public function test_overflowing_a_buffered_delta_leaves_its_previous_value_intact(): void
    {
        $rows = $this->stock('memory')->rows;
        foreach (['minimum' => PHP_INT_MIN, 'maximum' => PHP_INT_MAX] as $id => $limit) {
            $row = $rows->withKey($id)->insert()->incrementColumn('event_count', $limit);
            try {
                $row->incrementColumn('event_count', $limit <=> 0);
                static::fail('The accumulated delta must stay within the integer range.');
            } catch (\OverflowException) {
                static::assertSame(['event_count' => $limit], $row->get(['event_count']));
            }
        }
    }

    public function test_postgres_checks_the_upsert_candidate_even_when_the_updated_row_would_pass(): void
    {
        $fixture = $this->stock('postgres');
        $fixture->connection()->executeStatement('ALTER TABLE ' . $fixture->tableName . ' ADD CHECK (units >= 0)');
        $fixture->seed(['id' => 'existing', 'units' => 10, 'event_count' => 1]);
        $fixture->rows->withKey('existing')->upsert()->incrementColumn('units', -3)->incrementColumn('event_count', 1);

        try {
            $fixture->flush();
            static::fail('The candidate for insertion violates the check.');
        } catch (DriverException $exception) {
            static::assertSame('23514', $exception->getSQLState());
            static::assertSame(['units' => 10], $fixture->stored('existing', ['units']));
        }
        $fixture->unit()->clear();
        $fixture->rows->withKey('existing')->incrementColumn('units', -3);
        $fixture->flush();

        static::assertSame(['units' => 7], $fixture->stored('existing', ['units']));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function creationBackends(): iterable
    {
        yield 'in memory' => ['memory', true];
        yield 'in memory without absence protection' => ['memory', false];
        yield 'Postgres' => ['postgres', true];
        yield 'Postgres without absence protection' => ['postgres', false];
    }

    #[DataProvider('creationBackends')]
    public function test_insert_and_upsert_create_rows_and_updates_preserve_unspecified_columns(
        string $backend,
        bool $allowAbsentObservations,
    ): void {
        $fixture = $this->fixture($backend, allowAbsentObservations: $allowAbsentObservations);
        $rows = $fixture->rows;
        $rows->withKey('inserted')->insert()->setColumn('status', 'first');
        $rows->withKey('inserted')->setColumn('note', 'preserved');
        $rows->withKey('upserted')->setColumn('status', 'new')->upsert();
        $rows->withKey('absent')->expectAbsent()->insert()->setColumn('status', 'created');
        $fixture->flush();
        static::assertSame(
            ['status' => 'first', 'note' => 'preserved'],
            $fixture->stored('inserted', ['status', 'note']),
        );
        static::assertSame(['status' => 'new'], $fixture->stored('upserted', ['status']));
        static::assertSame(['status' => 'created'], $fixture->stored('absent', ['status']));
        $rows->clear();

        $rows->withKey('inserted')->expectColumnValue('status', 'first')->setColumn('status', 'second');
        $rows->withKey('upserted')->upsert()->setColumn('note', 'added');
        $fixture->flush();
        static::assertSame(
            ['status' => 'second', 'note' => 'preserved'],
            $fixture->stored('inserted', ['status', 'note']),
        );
        static::assertSame(['status' => 'new', 'note' => 'added'], $fixture->stored('upserted', ['status', 'note']));
    }

    public function test_postgres_inserts_with_different_columns_preserve_defaults_and_explicit_nulls(): void
    {
        $fixture = $this->stock('postgres');
        $connection = $fixture->connection();
        $table = $connection->quoteSingleIdentifier($fixture->tableName);
        $connection->executeStatement(
            'ALTER TABLE '
            . $table
            . " ALTER COLUMN status SET DEFAULT 'draft', ALTER COLUMN units SET DEFAULT 12,"
            . ' ALTER COLUMN event_count SET DEFAULT 2',
        );
        $fixture->rows->withKey('a')->insert()->setColumn('status', null)->incrementColumn('units', 3);
        $fixture->rows->withKey('b')->insert()->setColumn('note', 'explicit')->incrementColumn('event_count', 9);
        $fixture->rows->withKey('c')->insert();

        $fixture->flush();

        $columns = ['status', 'note', 'units', 'event_count'];
        static::assertSame(
            ['status' => null, 'note' => null, 'units' => 3, 'event_count' => 2],
            $fixture->stored('a', $columns),
        );
        static::assertSame(
            ['status' => 'draft', 'note' => 'explicit', 'units' => 12, 'event_count' => 9],
            $fixture->stored('b', $columns),
        );
        static::assertSame(
            ['status' => 'draft', 'note' => null, 'units' => 12, 'event_count' => 2],
            $fixture->stored('c', $columns),
        );
    }

    #[DataProvider('creationBackends')]
    public function test_insert_rejects_an_existing_row_without_overwriting_it(
        string $backend,
        bool $allowAbsentObservations,
    ): void {
        $fixture = $this->fixture($backend, allowAbsentObservations: $allowAbsentObservations);
        $fixture->seed(['id' => 'existing', 'status' => 'original']);
        $fixture->rows->withKey('another')->insert()->setColumn('note', 'rolled back');
        $fixture->rows->withKey('existing')->insert()->setColumn('status', 'replacement');
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'original'], $fixture->stored('existing', ['status']));
            static::assertFalse($fixture->stored('another'));
        }
    }

    #[DataProvider('backends')]
    public function test_multiple_deletions_preserve_other_rows_and_roll_back_when_a_row_is_missing(string $backend): void
    {
        $fixture = $this->fixture($backend);
        foreach (['first' => 'draft', 'second' => null, 'untouched' => null] as $id => $note) {
            $fixture->seed(['id' => $id, 'status' => 'pending', 'note' => $note]);
        }
        $fixture->rows->withKey('first')->expectColumnValue('note', 'draft')->delete();
        $fixture->rows->withKey('second')->expectColumnValue('note', null)->delete();
        $fixture->flush();
        static::assertFalse($fixture->stored('first'));
        static::assertFalse($fixture->stored('second'));
        static::assertSame(['status' => 'pending'], $fixture->stored('untouched', ['status']));
        $fixture->rows->clear();
        $fixture->rows->withKey('untouched')->delete();
        $fixture->rows->withKey('missing')->delete();
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'pending'], $fixture->stored('untouched', ['status']));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function replacements(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach (['insert', 'upsert'] as $operation) {
                yield $backend . ' ' . $operation => [$backend, $operation];
            }
        }
    }

    #[DataProvider('replacements')]
    public function test_replacement_discards_old_columns_and_preserves_the_original_expectation(
        string $backend,
        string $operation,
    ): void {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'old', 'note' => 'discarded']);
        $rows = $fixture->rows;
        $rows->withKey('row')->expectColumnValue('status', 'old')->delete();
        $rows->withKey('row')->{$operation}()->setColumn('status', 'new');
        static::assertSame(['status' => 'new'], $rows->withKey('row')->get(['status', 'note']));
        $fixture->flush();
        static::assertSame(['status' => 'new', 'note' => null], $fixture->stored('row', ['status', 'note']));
        $rows->clear();

        $rows->withKey('row')->expectColumnValue('status', 'new')->delete();
        $rows->withKey('row')->{$operation}()->setColumn('status', 'replacement');
        $fixture->seed(['id' => 'row', 'status' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'concurrent'], $fixture->stored('row', ['status']));
        }
    }

    public function test_later_operations_merge_or_cancel_buffered_changes(): void
    {
        $fixture = $this->fixture();
        $fixture->seed(['id' => 'row', 'status' => 'old', 'note' => 'draft']);
        $rows = $fixture->rows;
        $rows->withKey('row')->expectColumnValue('status', 'old')->setColumn('note', 'changed');
        $rows->withKey('row')->expectColumnValue('note', 'changed')->delete();
        $rows->withKey('cancelled')->insert()->setColumn('status', 'new');
        $rows->withKey('cancelled')->delete();
        $fixture->flush();
        static::assertFalse($fixture->stored('row'));
        static::assertFalse($fixture->stored('cancelled'));
    }

    #[DataProvider('backends')]
    public function test_optional_writes_apply_to_rows_present_at_flush(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'update-removed', 'units' => 10, 'event_count' => 1]);
        $fixture->seed(['id' => 'delete-removed', 'units' => 10, 'event_count' => 1]);

        foreach (['new', 'absent', 'removed'] as $suffix) {
            $rows
                ->withKey('update-' . $suffix)
                ->updateIfPresent()
                ->setColumn('status', 'archived')
                ->incrementColumn('units', -2);
            $rows->withKey('delete-' . $suffix)->deleteIfPresent();
        }

        $fixture->seed(['id' => 'update-new', 'units' => 12, 'event_count' => 3, 'note' => 'keep']);
        $fixture->seed(['id' => 'delete-new', 'units' => 8, 'event_count' => 2]);
        $fixture->delete('update-removed');
        $fixture->delete('delete-removed');
        $fixture->flush();

        static::assertSame(
            ['status' => 'archived', 'units' => 10, 'event_count' => 3, 'note' => 'keep'],
            $fixture->stored('update-new', ['status', 'units', 'event_count', 'note']),
        );
        foreach (['update-absent', 'update-removed', 'delete-new', 'delete-absent', 'delete-removed'] as $key) {
            static::assertFalse($fixture->stored($key));
        }
        static::assertFalse($rows->hasPendingChanges());

        $rows->withKey('update-absent')->updateIfPresent()->setColumn('status', 'archived');
        $rows->withKey('delete-new')->deleteIfPresent();
        $fixture->flush();
        static::assertFalse($fixture->stored('update-absent'));
        static::assertFalse($fixture->stored('delete-new'));
    }

    #[DataProvider('backends')]
    public function test_optional_writes_compose_with_local_insertions_and_deletions(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'existing', 'status' => 'old', 'note' => 'discard']);
        $fixture->seed(['id' => 'removed', 'status' => 'old']);
        $rows->withKey('new')->insert()->updateIfPresent()->setColumn('status', 'new');
        $rows->withKey('cancelled')->insert()->setColumn('status', 'new')->deleteIfPresent();
        $rows->withKey('removed')->delete()->updateIfPresent()->setColumn('status', 'ignored');
        $rows->withKey('existing')->deleteIfPresent()->insert()->setColumn('status', 'replacement');
        $rows->withKey('missing')->deleteIfPresent()->upsert()->setColumn('status', 'replacement');
        $fixture->flush();

        static::assertSame(['status' => 'new'], $fixture->stored('new', ['status']));
        static::assertFalse($fixture->stored('cancelled'));
        static::assertFalse($fixture->stored('removed'));
        static::assertSame(['status' => 'replacement'], $fixture->stored('existing', ['status']));
        static::assertNull($rows->withKey('existing')->get(['note'])['note'] ?? null);
        static::assertSame(['status' => 'replacement'], $fixture->stored('missing', ['status']));
    }

    #[DataProvider('backends')]
    public function test_deleting_expected_absent_rows_only_checks_absence(string $backend): void
    {
        $fixture = $this->fixture($backend, allowAbsentObservations: true);
        $fixture->rows->withKey('absent')->expectAbsent()->delete();
        $fixture->flush();
        static::assertFalse($fixture->stored('absent'));

        static::assertFalse($fixture->rows->hasPendingChanges());
        $fixture->rows->withKey('absent')->expectAbsent()->delete();
        $fixture->seed(['id' => 'absent', 'status' => 'competing']);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'competing'], $fixture->stored('absent', ['status']));
        }
    }
}
