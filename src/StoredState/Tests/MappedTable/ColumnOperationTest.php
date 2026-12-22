<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\AppendJsonValue;
use Ultra\MappedTable\Column;
use Ultra\MappedTable\ColumnOperation;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MergeableColumnOperation;
use Ultra\MappedTable\MergeJsonObject;
use Ultra\MappedTable\PostgresExpression;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class ColumnOperationTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_a_custom_merge_uses_detached_literals_and_the_row_at_flush(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 1, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $minimum = new MinimumUnits(8);
        $row->update(['units' => $minimum]);
        $minimum->value = 99;
        $row->update(
            new RowChanges()
                ->apply('units', new MinimumUnits(5))
                ->apply('units', new MinimumUnits(6)),
        );
        $row->update(['units' => new MinimumUnits(7)]);
        static::assertCount(1, $fixture->rows->updatePlan()->rowUpdates);
        static::assertSame(['units' => 8], $row->get(['units']));

        $fixture->seed(['id' => 'a', 'units' => 15, 'event_count' => 0]);
        $fixture->flush();
        static::assertSame(['units' => 15], $fixture->stored('a', ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_declined_merge_and_other_column_references_keep_their_instruction_boundaries(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 2, 'event_count' => 11]);
        $row = $fixture->rows->withKey('a');
        $row->update(['units' => new MinimumUnits(6)]);
        $row->update(['units' => new MinimumUnits(-1)]);
        $row->update(['units' => new MinimumUnits(Column::ref('event_count'))]);
        $row->update(['units' => new MinimumUnits(4)]);
        $row->update(new RowChanges()->apply('units', new MinimumUnits(20), when: RowCondition::equals('units', 4)));
        static::assertCount(5, $fixture->rows->updatePlan()->rowUpdates);
        static::assertSame(['units' => 11], $row->get(['units']));
        $fixture->flush();
        static::assertSame(['units' => 11], $fixture->stored('a', ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_reference_to_an_earlier_assignment_keeps_its_own_type_when_merging(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 1, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->update(new RowChanges()->set('event_count', 11)->apply(
            'units',
            new MinimumUnits(Column::ref('event_count')),
        ));
        $row->update(['event_count' => 3, 'units' => new MinimumUnits(7)]);
        static::assertCount(2, $fixture->rows->updatePlan()->ordered);
        $fixture->flush();
        static::assertSame(['units' => 11, 'event_count' => 3], $fixture->stored('a', ['units', 'event_count']));
    }

    #[DataProvider('backends')]
    public function test_an_operation_without_a_merge_rule_keeps_each_execution_on_unknown_inputs(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 2, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->update(['units' => new Square()]);
        $row->update(['units' => new Square()]);
        static::assertCount(2, $fixture->rows->updatePlan()->rowUpdates);
        $fixture->flush();
        static::assertSame(['units' => 16], $fixture->stored('a', ['units']));
    }

    #[DataProvider('backends')]
    public function test_known_inputs_reduce_custom_and_json_operations_to_final_assignments(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        foreach (['ordered', 'separate'] as $id) {
            $fixture->seed(['id' => $id, 'units' => 3, 'event_count' => 0]);
        }
        $rows->withKey('ordered')->update(
            new RowChanges()
                ->set('units', 10)
                ->apply('units', new Square())
                ->set('payload', [1])
                ->appendJsonValue('payload', 2),
        );
        $row = $rows->withKey('separate');
        $row->update(['units' => 10, 'payload' => [1]]);
        $row->update(['units' => new Square(), 'payload' => new AppendJsonValue(2)]);

        $expected = ['units' => 100, 'payload' => [1, 2]];
        $writes = $rows->updatePlan()->rowUpdates;
        static::assertCount(2, $writes);
        foreach ($writes as $write) {
            static::assertEquals($expected, $write->setColumns);
        }
        $fixture->flush();
        foreach (['ordered', 'separate'] as $id) {
            static::assertSame($expected, $fixture->stored($id, array_keys($expected)));
        }
    }

    #[DataProvider('backends')]
    public function test_combined_appends_keep_detached_elements_in_order_and_use_the_list_at_flush(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'a', 'payload' => null]);
        $row = $fixture->rows->withKey('a');
        $object = new \stdClass();
        $row->update(
            new RowChanges()
                ->appendJsonValue('payload', 1)
                ->appendJsonValue('payload', $object),
        );
        $object->late = true;
        $row->update(
            new RowChanges()
                ->appendJsonValue('payload', null)
                ->appendJsonValue('payload', [1, 2]),
        );
        $row->update(['payload' => new AppendJsonValue(1)]);

        static::assertCount(1, $fixture->rows->updatePlan()->ordered);
        $items = [1, new \stdClass(), null, [1, 2], 1];
        $preview = $row->get(['payload']);
        static::assertEquals(['payload' => $items], $preview);
        $preview['payload'][1]->changed = true;

        $fixture->seed(['id' => 'a', 'payload' => 'memory' === $backend ? [0] : '[0]']);
        $fixture->flush();
        static::assertEquals(['payload' => [0, ...$items]], $fixture->stored('a', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_combined_appends_respect_intervening_list_edits_and_conditions(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'a', 'payload' => null]);
        $row = $fixture->rows->withKey('a');
        $row->update(['payload' => new AppendJsonValue('a')]);
        $row->update(
            new RowChanges()
                ->removeJsonValue('payload', 'a')
                ->appendJsonValue('payload', 'b')
                ->appendJsonValue('payload', 'b'),
        );
        $row->update(
            new RowChanges()
                ->addJsonValueIfAbsent('payload', 'b')
                ->addJsonValueIfAbsent('payload', 'c')
                ->appendJsonValue('payload', 'd', when: RowCondition::equals('payload', ['b', 'b', 'c']))
                ->appendJsonValue('payload', 'e'),
        );
        $expected = ['payload' => ['b', 'b', 'c', 'd', 'e']];
        static::assertSame($expected, $row->get(['payload']));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_combined_appends_require_a_json_array_at_flush(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'a', 'payload' => 'memory' === $backend ? new \stdClass() : '{}']);
        $row = $fixture->rows->withKey('a');
        $row->update(['payload' => new AppendJsonValue(1)]);
        $row->update(['payload' => new AppendJsonValue(2)]);

        $this->expectException('postgres' === $backend ? DriverException::class : \InvalidArgumentException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_combined_object_merges_replace_top_level_keys_and_preserve_sql_null(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('object')->insert(['payload' => ['kept' => true]]);
        $rows->withKey('null')->insert(['payload' => null]);
        $fixture->flush();

        foreach (['object', 'null'] as $id) {
            $row = $rows->withKey($id);
            $row->update(['payload' => new MergeJsonObject(['outer' => ['old' => 1]])]);
            $row->update(new RowChanges()->mergeJsonObject('payload', ['outer' => ['new' => 2]]));
            $row->update(['payload' => new MergeJsonObject((object) ['0' => null])]);
        }
        static::assertCount(2, $rows->updatePlan()->ordered);
        $expected = [['payload' => ['kept' => true, 'outer' => ['new' => 2], 0 => null]], ['payload' => null]];
        static::assertEquals($expected, $rows->getMany(['object', 'null'], ['payload']));
        $fixture->flush();
        static::assertEquals($expected, $rows->getMany(['object', 'null'], ['payload']));
    }

    #[DataProvider('backends')]
    public function test_large_object_merges_keep_the_first_base_and_last_property_on_both_branches(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('stored')->insert(['payload' => ['base' => 'stored']]);
        $fixture->flush();

        $changes = new RowChanges()->mergeJsonObject('payload', ['count' => 3]);
        $properties = [];
        for ($i = 0; $i < 150; ++$i) {
            $properties['k' . $i] = $i;
            $changes = $changes->mergeJsonObject('payload', ['k' . $i => $i, 'last' => $i]);
        }
        foreach (['new', 'stored'] as $id) {
            $row = $rows->withKey($id);
            $row->insertIfAbsent(['payload' => ['base' => 'new']]);
            $row->update(['payload' => new MergeJsonObject(['first' => true])]);
            $row->update($changes);
            $row->update(new RowChanges()->incrementJsonKey('payload', 'count', 2));
            $row->update(['payload' => new MergeJsonObject(['k0' => null])]);
        }

        static::assertCount(2, $rows->updatePlan()->ordered);
        $expected = [];
        foreach (['new', 'stored'] as $id) {
            $expected[] = [
                'payload' => ['base' => $id, 'first' => true, 'count' => 5, 'last' => 149, 'k0' => null] + $properties,
            ];
        }
        static::assertEquals($expected, $rows->getMany(['new', 'stored'], ['payload']));
        $fixture->flush();
        static::assertEquals($expected, $rows->getMany(['new', 'stored'], ['payload']));
    }

    #[DataProvider('backends')]
    public function test_a_known_target_does_not_freeze_a_stored_condition_or_operand(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 11, 'status' => 'pending']);
        $row = $fixture->rows->withKey('a');
        $row->update(['units' => 10]);
        $row->update(
            new RowChanges()
                ->apply('units', new Maximum(Column::ref('event_count')), when: RowCondition::equals('status', 'ready'))
                ->set('event_count', Column::ref('units'))
                ->apply('units', new Square()),
        );
        $columns = ['units', 'event_count'];
        static::assertSame(['units' => 100, 'event_count' => 10], $row->get($columns));

        $fixture->seed(['id' => 'a', 'units' => 3, 'event_count' => 12, 'status' => 'ready']);
        $fixture->flush();
        static::assertSame(['units' => 144, 'event_count' => 12], $fixture->stored('a', $columns));
    }

    #[DataProvider('backends')]
    public function test_a_missing_row_skips_even_a_known_computation_that_would_overflow(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $rows->withKey('ordered')->update(new RowChanges()->set('units', 65_536)->apply('units', new Square()));
        $row = $rows->withKey('separate');
        $row->update(['units' => 65_536]);
        $row->update(['units' => new Square()]);

        static::assertSame([null, null], $rows->getMany(['ordered', 'separate'], ['units']));
        $fixture->flush();
        static::assertFalse($fixture->stored('ordered', ['units']));
        static::assertFalse($fixture->stored('separate', ['units']));
    }

    #[DataProvider('backends')]
    public function test_built_in_operations_compose_with_custom_operations_and_json_conditions(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->rows->withKey('a')->insert(['units' => 3, 'event_count' => 1, 'payload' => ['a', 'a']]);
        $fixture->flush();
        $row = $fixture->rows->withKey('a');
        $row->update(
            new RowChanges()
                ->apply('units', new Maximum(new Increment(4), 5))
                ->removeJsonValue('payload', 'a', when: RowCondition::equals('units', 7))
                ->appendJsonValue('payload', 'b', when: RowCondition::equals('units', 5))
                ->addJsonValueIfAbsent('payload', 'c', when: RowCondition::atLeast('units', 7)),
        );
        $expected = ['units' => 7, 'payload' => ['c']];
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_crossed_conditional_copies_share_the_previous_assignment(string $backend): void
    {
        $fixture = $this->stock($backend);
        $edits = new RowChanges();
        for ($i = 0; $i < 26; ++$i) {
            $edits = $edits->set(
                0 === ($i % 2) ? 'note' : 'status',
                Column::ref(0 === ($i % 2) ? 'status' : 'note'),
                when: RowCondition::atLeast('units', $i),
            );
        }
        foreach (['a' => -1, 'b' => 28] as $id => $units) {
            $fixture->seed(['id' => $id, 'units' => $units, 'event_count' => 1, 'note' => 'N', 'status' => 'S']);
            $fixture->rows->withKey($id)->update($edits);
        }
        $columns = ['note', 'status'];
        $expected = [['note' => 'N', 'status' => 'S'], ['note' => 'S', 'status' => 'S']];
        static::assertSame($expected, $fixture->rows->getMany(['a', 'b'], $columns));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['a', 'b'], $columns));
    }

    #[DataProvider('backends')]
    public function test_an_unselected_constant_expression_is_never_evaluated(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 1, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->update(
            new RowChanges()
                ->set('units', 2_147_483_647)
                ->increment('units', 1)
                ->set('units', 0, when: RowCondition::atLeast('event_count', 0)),
        );
        static::assertSame(['units' => 0], $row->get(['units']));
        $fixture->flush();
        static::assertSame(['units' => 0], $fixture->stored('a', ['units']));
    }

    #[DataProvider('backends')]
    public function test_maps_copy_original_values_while_ordered_expressions_see_preceding_edits(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'status' => 'before', 'units' => 3, 'event_count' => 8]);
        $row = $fixture->rows->withKey('a');
        $row->update(['status' => 'after', 'note' => Column::ref('status')]);
        $row->update(
            new RowChanges()
                ->set('event_count', Column::ref('units'))
                ->increment('event_count', 1)
                ->set('active', true, when: RowCondition::atLeast('event_count', Column::ref('units')))
                ->set('version_a', Column::ref('status'))
                ->set('status', 'done'),
        );
        $expected = ['note' => 'before', 'version_a' => 'after', 'event_count' => 4, 'active' => true];
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_nested_operations_use_the_insert_candidate_or_the_row_at_flush(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'old', 'units' => 9, 'event_count' => 3]);
        $rows = $fixture->rows;
        $changes = new RowChanges()
            ->increment('units', 2)
            ->apply('event_count', new Maximum(new Maximum(Column::ref('units')), 5));
        foreach (['new', 'old'] as $id) {
            $rows->withKey($id)->upsert($changes, onInsert: ['event_count' => 1]);
        }
        static::assertSame(
            [['event_count' => 5], ['event_count' => 11], ['event_count' => 5]],
            $rows->getMany(['new', 'old', 'new'], ['event_count']),
        );
        $fixture->seed(['id' => 'old', 'units' => 1, 'event_count' => 22]);
        $fixture->flush();
        static::assertSame(['event_count' => 5], $fixture->stored('new', ['event_count']));
        static::assertSame(['event_count' => 22], $fixture->stored('old', ['event_count']));
    }

    #[DataProvider('backends')]
    public function test_reordered_and_repeated_parameters_are_bound_per_row_and_detached(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, batched: true);
        $owner = ['tenant' => 'shop', 'owner' => 'order'];
        $expected = [];
        foreach (['a', 'b'] as $id) {
            $key = $owner + ['id' => $id];
            $fixture->seed($key + ['status' => "text $id"]);
            $prefix = "'?:($id)";
            $op = new Decorate(Column::ref('status'), $prefix);
            $rows->withKey($key)->update(['note' => $op]);
            $op->prefix = 'changed after submission';
            $expected[] = ['note' => $prefix . "text $id" . $prefix];
        }
        $notes = static fn(): array => array_column($rows->rowsForOwner($owner, ['note']), 'columns');
        static::assertSame($expected, $notes());
        $fixture->flush($rows);
        static::assertSame($expected, $notes());
    }

    #[DataProvider('backends')]
    public function test_null_comparisons_and_skipped_custom_changes_preserve_prior_values(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'a', 'status' => null, 'note' => null]);
        $row = $fixture->rows->withKey('a');
        $row->update(new RowChanges()->set(
            'active',
            true,
            when: RowCondition::equals('note', Column::ref('status')),
        )->apply('note', new Decorate(Column::ref('status'), 'unused'), when: RowCondition::equals('active', false)));
        $expected = ['active' => true, 'note' => null];
        static::assertSame($expected, $row->get(array_keys($expected)));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', array_keys($expected)));
    }

    #[DataProvider('backends')]
    public function test_repeated_references_to_the_same_intermediate_value_stay_composable(string $backend): void
    {
        $fixture = $this->stock($backend);
        $highest = new Maximum(Column::ref('units'));
        for ($minimum = 1; $minimum <= 16; ++$minimum) {
            $highest = new Maximum($highest, $highest, $minimum);
        }
        $changes = new RowChanges()
            ->increment('units', 1)
            ->apply('units', $highest);
        foreach (['a' => 3, 'b' => 19] as $id => $units) {
            $fixture->seed(['id' => $id, 'units' => $units, 'event_count' => 1]);
            $fixture->rows->withKey($id)->update($changes);
        }
        $expected = [['units' => 16], ['units' => 20]];
        static::assertSame($expected, $fixture->rows->getMany(['a', 'b'], ['units']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['a', 'b'], ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_copy_used_only_in_a_condition_does_not_assign_the_intermediate_value(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'status' => new ColumnDefinition('status', type: 'varchar(3)'),
            ],
            batched: true,
        );
        foreach (['missing' => null, 'long' => 'abcdef', 'match' => 'abc'] as $id => $note) {
            $fixture->seed(['id' => $id, 'status' => 'old', 'note' => $note, 'active' => true]);
            $row = $fixture->rows->withKey($id);
            $row->update(new RowChanges()->set('status', Column::ref('note'))->set(
                'active',
                false,
                when: RowCondition::equals('status', 'abc'),
            )->set('status', 'end'));
            static::assertSame(['status' => 'end', 'active' => 'match' !== $id], $row->get(['status', 'active']));
        }
        $fixture->flush();
        foreach (['missing', 'long', 'match'] as $id) {
            static::assertSame(
                ['status' => 'end', 'active' => 'match' !== $id],
                $fixture->stored($id, ['status', 'active']),
            );
        }
    }

    #[DataProvider('backends')]
    public function test_an_integer_copy_takes_the_target_width_before_the_next_operation(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a', 'units' => 65536, 'event_count' => 0]);
        $row = $fixture->rows->withKey('a');
        $row->update(new RowChanges()->set('event_count', Column::ref('units'))->apply('event_count', new Square()));
        $expected = ['event_count' => 4294967296];
        static::assertSame($expected, $row->get(['event_count']));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', ['event_count']));
    }

    public function test_fallible_crossed_expressions_stop_before_unbounded_sql_expansion(): void
    {
        $fixture = $this->fixture('postgres', batched: true);
        $edits = new RowChanges();
        for ($i = 0; $i < 30; ++$i) {
            $edits = $edits->apply(
                0 === ($i % 2) ? 'note' : 'status',
                new Decorate(Column::ref(0 === ($i % 2) ? 'status' : 'note'), '*'),
                when: RowCondition::equals('id', (string) $i),
            );
        }
        $fixture->rows->withKey('a')->update($edits);
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('SQL nodes');
        $fixture->flush();
    }

    public function test_invalid_operands_fail_before_publication(): void
    {
        $rows = $this->stock('memory')->rows;
        $row = $rows->withKey('a');
        foreach ([
            ['units' => Column::ref('status')],
            ['units' => new Maximum(Column::ref('unknown'))],
            ['units' => new Maximum('not an integer')],
        ] as $invalid) {
            try {
                $row->update(['status' => 'temporary'] + $invalid);
                static::fail('An invalid reference or literal was accepted.');
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('onInsert');
        $row->upsert(['units' => new Maximum(5)]);
    }

    public function test_sql_function_names_cannot_contain_arbitrary_sql(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PostgresExpression::call('abs(1) + abs');
    }
}

/** @internal */
final readonly class Maximum implements ColumnOperation
{
    /** @var list<mixed> */
    private array $candidates;

    public function __construct(mixed ...$candidates)
    {
        $this->candidates = $candidates;
    }

    public function operands(string $target): array
    {
        return [Column::ref($target), ...$this->candidates];
    }

    public static function evaluate(array $values): mixed
    {
        return max($values);
    }

    public static function postgres(array $operands): PostgresExpression
    {
        return PostgresExpression::call('greatest', ...$operands);
    }
}

/** @internal */
final class Decorate implements ColumnOperation
{
    public function __construct(
        private readonly Column $input,
        public string $prefix,
    ) {}

    public function operands(string $target): array
    {
        return [$this->input, $this->prefix];
    }

    public static function evaluate(array $values): mixed
    {
        return null === $values[0] ? null : $values[1] . $values[0] . $values[1];
    }

    public static function postgres(array $operands): PostgresExpression
    {
        [$text, $prefix] = $operands;
        return PostgresExpression::binary(PostgresExpression::binary($prefix, '||', $text), '||', $prefix);
    }
}

/** @internal */
final class Square implements ColumnOperation
{
    public function operands(string $target): array
    {
        return [Column::ref($target)];
    }

    public static function evaluate(array $values): mixed
    {
        return $values[0] * $values[0];
    }

    public static function postgres(array $operands): PostgresExpression
    {
        return PostgresExpression::binary($operands[0], '*', $operands[0]);
    }
}

/** @internal */
final class MinimumUnits implements MergeableColumnOperation
{
    public function __construct(
        public int|Column $value,
    ) {}

    public function operands(string $target): array
    {
        return [Column::ref($target), $this->value];
    }

    public static function evaluate(array $values): mixed
    {
        return max($values);
    }

    public static function postgres(array $operands): PostgresExpression
    {
        return PostgresExpression::call('greatest', ...$operands);
    }

    public static function merge(array $previous, array $next): ?array
    {
        return $next[0] < 0 ? null : [max($previous[0], $next[0])];
    }
}
