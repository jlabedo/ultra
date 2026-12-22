<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\Column;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class RowConditionTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_ordered_comparisons_distinguish_the_boundary_and_null_on_either_side(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: ['score' => 'integer', 'target' => 'bigint'], batched: true);
        $target = Column::ref('target');
        $changes = new RowChanges()
            ->appendJsonValue('payload', '<', when: RowCondition::lessThan('score', $target))
            ->appendJsonValue('payload', '<=', when: RowCondition::atMost('score', $target))
            ->appendJsonValue('payload', '>', when: RowCondition::greaterThan('score', $target))
            ->appendJsonValue('payload', '>=', when: RowCondition::atLeast('score', $target))
            ->appendJsonValue('payload', 'not >=', when: RowCondition::not(RowCondition::atLeast('score', $target)));

        $inputs = [
            'below' => [1, 2],
            'equal' => [2, 2],
            'above' => [3, 2],
            'left' => [null, 2],
            'right' => [2, null],
        ];
        foreach ($inputs as $id => [$score, $limit]) {
            $fixture->seed(['id' => $id, 'score' => $score, 'target' => $limit, 'payload' => null]);
            $fixture->rows->withKey($id)->update($changes);
        }
        $keys = array_keys($inputs);
        $expected = [
            ['payload' => ['<', '<=', 'not >=']],
            ['payload' => ['<=', '>=']],
            ['payload' => ['>', '>=']],
            ['payload' => ['not >=']],
            ['payload' => ['not >=']],
        ];
        static::assertSame($expected, $fixture->rows->getMany($keys, ['payload']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, ['payload']));
    }

    #[DataProvider('backends')]
    public function test_not_equals_distinguishes_one_stored_null_from_two(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $changes = new RowChanges()->set('active', false)->set(
            'active',
            true,
            when: RowCondition::notEquals('status', Column::ref('note')),
        )->set('note', 'known', when: RowCondition::notEquals('status', null));
        $inputs = ['both' => [null, null], 'left' => [null, 'a'], 'right' => ['a', null], 'same' => ['a', 'a']];
        foreach ($inputs as $id => [$status, $note]) {
            $fixture->seed(['id' => $id, 'status' => $status, 'note' => $note]);
            $fixture->rows->withKey($id)->update($changes);
        }
        $keys = array_keys($inputs);
        $expected = [
            ['active' => false, 'note' => null],
            ['active' => true, 'note' => 'a'],
            ['active' => true, 'note' => 'known'],
            ['active' => false, 'note' => 'known'],
        ];
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active', 'note']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active', 'note']));
    }

    #[DataProvider('backends')]
    public function test_reusing_a_comparison_respects_prior_edits_to_its_right_operand(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $matches = RowCondition::equals('status', Column::ref('note'));
        $keys = ['edited', 'original', 'edited_again'];
        foreach ($keys as $id) {
            $fixture->seed(['id' => $id, 'status' => 'a', 'note' => 'a', 'active' => null]);
            $changes = new RowChanges();
            if ('original' !== $id) {
                $changes = $changes->set('note', 'b');
            }
            $fixture->rows->withKey($id)->update($changes->set('active', true, when: $matches));
        }

        $expected = [['active' => null], ['active' => true], ['active' => null]];
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active']));
    }

    #[DataProvider('backends')]
    public function test_a_reused_condition_captures_nested_json_at_each_submission(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $keys = ['first', 'second'];
        foreach ($keys as $id) {
            $fixture->rows->withKey($id)->insert(['status' => 'open', 'payload' => [(object) ['tag' => 'a']]]);
        }
        $fixture->flush();

        $item = (object) ['tag' => 'a'];
        $matches = RowCondition::all(RowCondition::equals('status', 'open'), RowCondition::equals('payload', [$item]));
        $changes = new RowChanges()->set('active', true, when: $matches);
        $fixture->rows->withKey('first')->update($changes);
        $item->tag = 'b';
        $fixture->rows->withKey('second')->update($changes);
        $item->tag = 'a';

        $expected = [['active' => true], ['active' => null]];
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, ['active']));
    }

    #[DataProvider('backends')]
    public function test_nested_conditions_see_the_counter_between_edits(string $backend): void
    {
        $fixture = $this->stock($backend);
        $eligible = RowCondition::all(
            RowCondition::notEquals('status', 'blocked'),
            RowCondition::any(
                RowCondition::equals('note', 'override'),
                RowCondition::not(RowCondition::any(
                    RowCondition::lessThan('units', 2),
                    RowCondition::greaterThan('units', 4),
                )),
            ),
        );
        $inputs = [
            'ready' => [1, 1, 'open', null],
            'early' => [0, 1, 'open', null],
            'late' => [1, 4, 'open', null],
            'override' => [4, 1, 'open', 'override'],
            'blocked' => [2, 1, 'blocked', 'override'],
        ];
        foreach ($inputs as $id => [$units, $delta, $status, $note]) {
            $fixture->seed(compact('id', 'units', 'status', 'note') + ['event_count' => 0]);
            $changes = new RowChanges()
                ->set('active', false)
                ->increment('units', $delta)
                ->set('active', true, when: $eligible)
                ->set('units', 0);
            $fixture->rows->withKey($id)->update($changes);
        }
        $keys = array_keys($inputs);
        $expected = [true, false, false, true, false];
        static::assertSame($expected, array_column($fixture->rows->getMany($keys, ['active']), 'active'));
        $fixture->flush();
        static::assertSame($expected, array_column($fixture->rows->getMany($keys, ['active']), 'active'));
    }

    #[DataProvider('backends')]
    public function test_an_unset_operand_stays_unknown_until_another_branch_decides_the_condition(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'status' => null]);
        $blocked = RowCondition::equals('status', 'blocked');
        $never = RowCondition::equals('id', 'other');
        $changes = new RowChanges()
            ->set('payload', [])
            ->appendJsonValue('payload', 'negated', when: RowCondition::not($blocked))
            ->appendJsonValue('payload', 'different', when: RowCondition::notEquals('status', 'blocked'))
            ->appendJsonValue('payload', 'any', when: RowCondition::any($blocked, RowCondition::not($never)))
            ->appendJsonValue('payload', 'not all', when: RowCondition::not(RowCondition::all($blocked, $never)));
        $fixture->rows->withKey('new')->upsert($changes);
        $fixture->rows->withKey('existing')->upsert($changes);

        $expected = [
            ['payload' => ['any', 'not all']],
            ['payload' => ['negated', 'different', 'any', 'not all']],
        ];
        static::assertSame($expected, $fixture->rows->getMany(['new', 'existing'], ['payload']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['new', 'existing'], ['payload']));
    }
}
