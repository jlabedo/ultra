<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\AppendJsonValue;
use Ultra\MappedTable\Column;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\Time\Instant;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class BatchedCompositionTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_interleaved_creations_and_counter_updates_compact_by_key(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'total', 'units' => 5, 'event_count' => 0]);
        $rows = $fixture->rows;
        for ($i = 1; $i <= 10; ++$i) {
            $rows->withKey("item-$i")->insert(['units' => 0, 'event_count' => 0]);
            $rows->withKey('total')->update(['units' => new Increment(1)]);
            $rows->withKey('summary')->upsert(['event_count' => new Increment(1)], onInsert: ['units' => 0]);
            $rows->withKey("item-$i")->update(['units' => $i]);
        }
        static::assertCount(12, $rows->updatePlan()->rowUpdates);
        $keys = ['total', 'summary', 'item-10'];
        $expected = [
            ['units' => 15, 'event_count' => 0],
            ['units' => 0, 'event_count' => 10],
            ['units' => 10, 'event_count' => 0],
        ];
        static::assertSame($expected, $rows->getMany($keys, ['units', 'event_count']));
        $fixture->flush();
        static::assertSame($expected, $rows->getMany($keys, ['units', 'event_count']));
    }

    #[DataProvider('backends')]
    public function test_a_merged_map_reads_all_columns_before_any_of_its_assignments(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $row = $fixture->rows->withKey('a');
        $row->insert(['status' => 'draft', 'note' => null]);
        $row->update(['status' => 'ready', 'note' => Column::ref('status')]);

        $expected = ['status' => 'ready', 'note' => 'draft'];
        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_one_update_combines_disjoint_targets_and_copies_a_known_value(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 10, 'status' => 'old']);
        $row = $fixture->rows->withKey('a');
        $row->update(['status' => 'draft', 'units' => new Increment(2)]);
        $row->update(['note' => Column::ref('status'), 'active' => true, 'event_count' => new Increment(1)]);

        $expected = ['status' => 'draft', 'note' => 'draft', 'active' => true, 'units' => 5, 'event_count' => 11];
        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_assignments_replace_a_delta_and_an_expression_but_keep_their_earlier_uses(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 0, 'status' => 'old', 'note' => 'before']);
        $row = $fixture->rows->withKey('a');
        $row->update(
            new RowChanges()
                ->increment('units', 2)
                ->set('event_count', Column::ref('units'))
                ->set('note', Column::ref('status')),
        );
        $row->update(['units' => 7, 'note' => null]);

        $expected = ['units' => 7, 'event_count' => 5, 'note' => null];
        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_copies_from_untouched_columns_replace_both_a_delta_and_a_literal(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 10, 'status' => 'old', 'note' => 'saved']);
        $row = $fixture->rows->withKey('a');
        $row->update(['units' => new Increment(2), 'status' => 'draft']);
        $row->update(['units' => Column::ref('event_count'), 'status' => Column::ref('note')]);

        $expected = ['units' => 10, 'status' => 'saved'];
        static::assertSame(['status' => 'saved'], $row->get(['status']));
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_a_map_copies_the_incremented_value_before_resetting_the_counter(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 4, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->update(['units' => new Increment(3)]);
        $row->update(['units' => 100, 'event_count' => Column::ref('units')]);

        $columns = ['units', 'event_count'];
        static::assertSame(['units' => 100, 'event_count' => 7], $row->get($columns));
        $fixture->seed(['id' => 'a', 'units' => 9, 'event_count' => 0]);
        $fixture->flush();
        static::assertSame(['units' => 100, 'event_count' => 12], $fixture->stored('a', $columns));
    }

    #[DataProvider('backends')]
    public function test_timestamped_updates_combine_increments_and_keep_the_last_timestamp(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'units' => new ColumnDefinition('units', type: 'integer'),
                'updated_at' => 'timestamptz',
            ],
            batched: true,
        );
        $fixture->seed(['id' => 'a', 'units' => 5]);
        $row = $fixture->rows->withKey('a');
        $last = '2026-01-01T10:00:02.123456Z';
        $row->update(['units' => new Increment(2), 'updated_at' => '2026-01-01T10:00:01Z']);
        $row->update(['units' => new Increment(3), 'updated_at' => $last]);

        static::assertCount(1, $fixture->rows->updatePlan()->rowUpdates);
        static::assertSame(['units' => 10, 'updated_at' => $last], $row->get(['units', 'updated_at']));
        $fixture->flush();
        $stored = $fixture->stored('a', ['units', 'updated_at']);
        static::assertSame(10, $stored['units']);
        static::assertTrue(Instant::parse($last)->equals(Instant::parse($stored['updated_at'])));
    }

    public function test_a_condition_on_a_timestamp_reads_the_value_rounded_by_postgres(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: ['recorded' => 'timestamp(0)'], batched: true);
        $row = $fixture->rows->withKey('a');
        $row->insert(['recorded' => '2026-01-01 10:00:00.123', 'active' => false]);
        $row->update(new RowChanges()->set(
            'active',
            true,
            when: RowCondition::equals('recorded', '2026-01-01 10:00:00'),
        ));

        $fixture->flush();
        static::assertSame(['active' => true], $fixture->stored('a', ['active']));
    }

    #[DataProvider('backends')]
    public function test_interleaved_upserts_combine_assignments_and_increments_with_constant_defaults(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'units' => new ColumnDefinition('units', type: 'integer'),
                'active' => new ColumnDefinition('active', type: 'boolean', defaultExpression: 'TRUE'),
            ],
            batched: true,
        );
        $fixture->seed(['id' => 'a', 'units' => 5, 'active' => true]);
        $rows = $fixture->rows;
        for ($i = 1; $i <= 10; ++$i) {
            foreach (['a', 'b'] as $id) {
                $rows->withKey($id)->upsert(['status' => $id . $i, 'units' => new Increment(1)]);
            }
        }
        static::assertCount(2, $rows->updatePlan()->ordered);
        $columns = ['status', 'units', 'active'];
        $a = ['status' => 'a10', 'units' => 15, 'active' => true];
        $b = ['status' => 'b10', 'units' => 10, 'active' => true];
        static::assertSame($a, $rows->withKey('a')->get($columns));
        static::assertSame($b, $rows->withKey('b')->get($columns));
        $fixture->flush();
        static::assertSame($a, $fixture->stored('a', $columns));
        static::assertSame($b, $fixture->stored('b', $columns));
    }

    #[DataProvider('backends')]
    public function test_only_the_first_initial_value_is_used_when_combining_upsert_increments(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'stored', 'units' => 17, 'event_count' => 3]);
        foreach (['new' => 13, 'stored' => 20] as $id => $expected) {
            $row = $fixture->rows->withKey($id);
            $row->upsert(self::increments('units', 4), onInsert: ['units' => 10]);
            $row->upsert(self::increments('units', -2), onInsert: ['units' => 100]);
            $row->upsert(self::increments('units', 1));
            static::assertSame(['units' => $expected], $row->get(['units']));
        }
        static::assertCount(2, $fixture->rows->updatePlan()->ordered);
        $fixture->flush();
        static::assertSame(['units' => 13], $fixture->stored('new', ['units']));
        static::assertSame(['units' => 20], $fixture->stored('stored', ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_following_increment_keeps_the_insert_base_and_the_relative_conflict_update(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'stored', 'units' => 17, 'event_count' => 3]);
        $expected = ['insert' => 5, 'new' => 15, 'stored' => 22];
        foreach ($expected as $id => $units) {
            $row = $fixture->rows->withKey($id);
            if ('insert' === $id) {
                $row->insert(self::increments('units', 2));
            } else {
                $row->upsert(self::increments('units', 2), onInsert: ['units' => 10]);
            }
            $row->update(['units' => new Increment(3)]);
            static::assertSame(['units' => $units], $row->get(['units']));
        }

        static::assertCount(3, $fixture->rows->updatePlan()->ordered);
        $fixture->flush();
        foreach ($expected as $id => $units) {
            static::assertSame(['units' => $units], $fixture->stored($id, ['units']));
        }
    }

    #[DataProvider('backends')]
    public function test_overflow_on_the_creation_path_keeps_valid_conflict_updates_separate(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 5, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->upsert(self::increments('units', 1), onInsert: ['units' => 2_147_483_646]);
        $row->upsert(self::increments('units', 1), onInsert: ['units' => 0]);
        static::assertCount(2, $fixture->rows->updatePlan()->ordered);
        $fixture->flush();
        static::assertSame(['units' => 7], $fixture->stored('a', ['units']));
    }

    #[DataProvider('backends')]
    public function test_maps_and_ordered_edits_share_one_upsert_for_the_last_value_and_total_increment(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'existing', 'units' => 3, 'event_count' => 40]);
        foreach (['existing', 'new'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->upsert(['units' => 5, 'event_count' => new Increment(1)]);
            $row->upsert(new RowChanges()->set('units', 7)->increment('event_count', 2));
            static::assertSame(['units' => 7], $row->get(['units']));
        }

        static::assertCount(2, $fixture->rows->updatePlan()->ordered);
        $fixture->flush();
        foreach (['existing' => 43, 'new' => 3] as $id => $count) {
            static::assertSame(
                ['units' => 7, 'event_count' => $count],
                $fixture->stored($id, ['units', 'event_count']),
            );
        }
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function integerBounds(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach (['update', 'upsert'] as $method) {
                yield "$name $method int32 min" => [$backend, $method, 'units', -2_147_483_648];
                yield "$name $method int32 max" => [$backend, $method, 'units', 2_147_483_647];
                yield "$name $method int64 min" => [$backend, $method, 'event_count', PHP_INT_MIN];
                yield "$name $method int64 max" => [$backend, $method, 'event_count', PHP_INT_MAX];
            }
        }
    }

    #[DataProvider('integerBounds')]
    public function test_merged_increments_apply_the_net_change_without_writing_an_overflowing_prefix(
        string $backend,
        string $method,
        string $column,
        int $limit,
    ): void {
        $fixture = $this->stock($backend);
        $sign = $limit <=> 0;
        $initial = [$column => $limit - $sign] + ['units' => 0, 'event_count' => 0];
        $fixture->seed(['id' => 'row'] + $initial);
        $row = $fixture->rows->withKey('row');
        foreach ([-$sign, 3 * $sign, -3 * $sign, $sign] as $delta) {
            $row->{$method}(self::increments($column, $delta));
        }

        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        static::assertSame($initial, $row->get(array_keys($initial)));
        $fixture->flush();
        static::assertSame($initial, $fixture->stored('row', array_keys($initial)));
    }

    /** @return iterable<string, array{string, string, string, int, bool}> */
    public static function overflows(): iterable
    {
        foreach (self::integerBounds() as $name => $case) {
            yield "$name merged final overflow" => [...$case, true];
            yield "$name separate intermediate overflow" => [...$case, false];
        }
    }

    #[DataProvider('overflows')]
    public function test_every_written_counter_must_fit_the_column(
        string $backend,
        string $method,
        string $column,
        int $limit,
        bool $mergeWrites,
    ): void {
        $fixture = $this->stock($backend);
        $rows = $fixture->newRows(mergeWrites: $mergeWrites);
        $sign = $limit <=> 0;
        $initial = [$column => $limit - $sign] + ['units' => 0, 'event_count' => 0];
        $fixture->seed(['id' => 'row'] + $initial);
        $row = $rows->withKey('row');
        $deltas = $mergeWrites ? [-$sign, 3 * $sign] : [-$sign, 3 * $sign, -3 * $sign, $sign];
        foreach ($deltas as $delta) {
            $row->{$method}(self::increments($column, $delta));
        }

        $error = 'units' === $column ? \InvalidArgumentException::class : \OverflowException::class;
        try {
            $row->get([$column]);
            static::fail('The second increment exceeds the column range.');
        } catch (\InvalidArgumentException|\OverflowException $e) {
            static::assertInstanceOf($error, $e);
        }
        try {
            $fixture->flush($rows);
            static::fail('The value written to storage exceeds the column range.');
        } catch (DriverException $e) {
            static::assertSame('postgres', $backend);
            static::assertSame('22003', $e->getSQLState());
        } catch (\InvalidArgumentException|\OverflowException $e) {
            static::assertSame('memory', $backend);
            static::assertInstanceOf($error, $e);
        }
        static::assertSame($initial, $fixture->stored('row', array_keys($initial)));
    }

    #[DataProvider('backends')]
    public function test_valid_increments_can_have_a_sum_wider_than_the_column_or_php_integer(string $backend): void
    {
        $fixture = $this->stock($backend);
        $expected = [];
        foreach (['update', 'upsert'] as $method) {
            foreach (['units' => 2_147_483_647, 'event_count' => PHP_INT_MAX] as $column => $limit) {
                $id = "$method-$column";
                $fixture->seed(['id' => $id, 'units' => -1, 'event_count' => -1]);
                $row = $fixture->rows->withKey($id);
                foreach ([$limit, 1] as $delta) {
                    $row->{$method}(self::increments($column, $delta));
                }
                $expected[$id] = [$column => $limit];
                static::assertSame($expected[$id], $row->get([$column]));
            }
        }
        $fixture->flush();
        foreach ($expected as $id => $values) {
            static::assertSame($values, $fixture->stored($id, array_keys($values)));
        }
    }

    #[DataProvider('backends')]
    public function test_a_valid_total_cannot_hide_an_invalid_first_upsert_candidate(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => -1, 'event_count' => 0]);
        $row = $fixture->rows->withKey('row');
        $row->upsert(self::increments('units', 2_147_483_648));
        $row->upsert(self::increments('units', -1));

        $this->expectException('postgres' === $backend ? DriverException::class : \InvalidArgumentException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['units' => -1], $fixture->stored('row', ['units']));
        }
    }

    /** @return array<string, Increment> Both counters are required on each upsert candidate. */
    private static function increments(string $column, int $delta): array
    {
        $other = 'units' === $column ? 'event_count' : 'units';
        return [$column => new Increment($delta), $other => new Increment(0)];
    }

    public function test_later_increments_and_clear_leave_a_captured_plan_unchanged(): void
    {
        $fixture = $this->stock('memory');
        $fixture->seed(['id' => 'row', 'units' => 10, 'event_count' => 0]);
        $rows = $fixture->rows;
        $row = $rows->withKey('row');
        $row->update(['units' => new Increment(2)]);
        $snapshot = $rows->updatePlan();
        $row->update(['units' => new Increment(3)]);
        static::assertSame(['units' => 15], $row->get(['units']));

        $rows->clear();
        $rows->withKey('row')->update(['units' => new Increment(-1)]);
        $fixture->flush();
        static::assertSame(['units' => 9], $fixture->stored('row', ['units']));
        static::assertSame(['units' => 2], $snapshot->rowUpdates[0]->increments);
        static::assertSame($snapshot->rowUpdates, $snapshot->ordered);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function mixedWrites(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach (['insert', 'upsert', 'reconcile'] as $creation) {
                yield "$name $creation status first" => [$backend, $creation, true];
                yield "$name $creation note first" => [$backend, $creation, false];
            }
        }
    }

    #[DataProvider('mixedWrites')]
    public function test_updates_affect_only_rows_present_before_the_creation_instruction(
        string $backend,
        string $creation,
        bool $statusFirst,
    ): void {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $ids = ['new'];
        if ('insert' !== $creation) {
            $fixture->seed(['id' => 'old', 'status' => 'before']);
            $ids[] = 'old';
        }
        $desired = [];
        foreach ($ids as $id) {
            $row = $rows->withKey($id);
            $status = ['status' => 'existing'];
            $note = ['note' => 'common'];
            $row->update($statusFirst ? $status : $note);
            $row->update($statusFirst ? $note : $status);
            $row->update(new RowChanges()->set('note', 'matched', when: RowCondition::equals('status', 'existing')));
            if ('reconcile' === $creation) {
                $desired[] = new MappedRow(['id' => $id], ['active' => true]);
            } elseif ('insert' === $creation) {
                $row->insert(['active' => true]);
            } else {
                $row->upsert(['active' => true]);
            }
        }
        if ([] !== $desired) {
            $rows->reconcileRows($desired);
        }

        $columns = ['status', 'note', 'active'];
        $expected = [['active' => true]];
        if ('insert' !== $creation) {
            $expected[] = ['status' => 'existing', 'note' => 'matched', 'active' => true];
        }
        static::assertSame($expected, $rows->getMany($ids, $columns));
        $fixture->flush();
        $expected[0] = ['status' => null, 'note' => null] + $expected[0];
        static::assertSame($expected, $rows->getMany($ids, $columns));
    }

    #[DataProvider('backends')]
    public function test_a_copy_and_condition_see_the_appended_list_before_removal(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: ['archive' => 'jsonb'], batched: true);
        $row = $fixture->rows->withKey('a');
        $row->insert(['payload' => [0], 'status' => 'draft']);
        for ($i = 1; $i <= 65; ++$i) {
            $row->update(['payload' => new AppendJsonValue($i)]);
        }
        static::assertSame(['payload' => range(0, 65)], $row->get(['payload']));
        $snapshot = $fixture->rows->updatePlan();
        $row->update(
            new RowChanges()
                ->set('archive', Column::ref('payload'))
                ->set('status', 'complete', when: RowCondition::equals('payload', range(0, 65)))
                ->removeJsonValue('payload', 0),
        );

        $expected = ['archive' => range(0, 65), 'payload' => range(1, 65), 'status' => 'complete'];
        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
        static::assertSame(range(0, 65), $snapshot->rowUpdates[0]->setColumns['payload']);
    }

    #[DataProvider('backends')]
    public function test_appends_preserve_the_creation_list_and_use_the_conflicting_list_at_flush(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        foreach (['new', 'taken'] as $id) {
            $row = $rows->withKey($id);
            $row->insertIfAbsent(['payload' => ['initial']]);
            $row->update(['payload' => new AppendJsonValue(new \stdClass())]);
            for ($i = 1; $i <= 65; ++$i) {
                $row->update(['payload' => new AppendJsonValue($i)]);
            }
        }
        $plan = $rows->updatePlan();
        static::assertCount(2, $plan->ordered);
        $candidate = $plan->rowUpdates[0]->initialValues;
        $candidate['payload'][1]->changed = true;
        $suffix = [new \stdClass(), ...range(1, 65)];
        $created = ['payload' => ['initial', ...$suffix]];
        $preview = $rows->getMany(['new', 'taken'], ['payload']);
        static::assertEquals([$created, $created], $preview);
        $preview[0]['payload'][1]->changed = true;

        $fixture->seed(['id' => 'taken', 'payload' => 'memory' === $backend ? ['stored'] : '["stored"]']);
        $fixture->flush();
        static::assertEquals($created, $fixture->stored('new', ['payload']));
        static::assertEquals(['payload' => ['stored', ...$suffix]], $fixture->stored('taken', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_mixed_edits_to_one_column_use_separate_initial_and_stored_values(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $rows->withKey('old')->insert(['units' => 5, 'event_count' => 0, 'payload' => ['a']]);
        $fixture->flush();

        foreach (['new', 'old'] as $id) {
            $row = $rows->withKey($id);
            $row->update(
                new RowChanges()
                    ->increment('units', 10)
                    ->appendJsonValue('payload', 'existing'),
            );
            $row->upsert(
                new RowChanges()
                    ->increment('units', 2)
                    ->appendJsonValue('payload', 'common')
                    ->set('event_count', 1),
            );
        }

        $columns = ['units', 'payload'];
        $expected = [
            ['units' => 2, 'payload' => ['common']],
            ['units' => 17, 'payload' => ['a', 'existing', 'common']],
        ];
        static::assertSame($expected, $rows->getMany(['new', 'old'], $columns));
        $fixture->flush();
        static::assertSame($expected, $rows->getMany(['new', 'old'], $columns));
    }

    #[DataProvider('backends')]
    public function test_nested_conditions_capture_each_branch_before_a_later_assignment_merges_their_inputs(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'old', 'status' => 'before']);
        $rows = $fixture->rows;
        foreach (['new', 'old'] as $id) {
            $row = $rows->withKey($id);
            $row->update(['status' => 'existing']);
            $row->update(new RowChanges()->set('note', 'initial')->set(
                'note',
                'matched',
                when: RowCondition::equals('status', 'existing'),
            ));
            $row->upsert(['status' => 'same', 'active' => false]);
            $row->update(new RowChanges()->set('active', true, when: RowCondition::equals('note', 'matched'))->set(
                'note',
                'same',
            ));
        }

        $expected = [['active' => false], ['active' => true]];
        static::assertSame($expected, $rows->getMany(['new', 'old'], ['active']));
        $fixture->flush();
        static::assertSame($expected, $rows->getMany(['new', 'old'], ['active']));
    }
}
