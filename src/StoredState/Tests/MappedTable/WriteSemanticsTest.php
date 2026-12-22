<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\AppendJsonValue;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\IncrementJsonKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class WriteSemanticsTest extends RowSetTestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function writeModels(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield "$name optimistic" => [$backend, false];
            yield "$name batched" => [$backend, true];
        }
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_cannot_overwrite_a_strict_insert(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $row = $rows->withKey('new');
        $row->insert(['units' => 3, 'event_count' => PHP_INT_MAX, 'status' => 'active', 'payload' => ['a']]);
        $rows->withKey('new')->insertIfAbsent(
            new RowChanges()
                ->set('status', 'default')
                ->set('units', 0)
                ->set('note', 'default')
                ->increment('event_count', 1)
                ->set('note', 'conditional', when: RowCondition::equals('status', 'active'))
                ->appendJsonValue('payload', 'default'),
        );
        static::assertCount(1, $rows->updatePlan()->rowUpdates);
        $row->update(new RowChanges()->increment('units', 1));
        $expected = ['units' => 4, 'event_count' => PHP_INT_MAX, 'status' => 'active', 'payload' => ['a']];
        static::assertSame($expected, $row->get([...array_keys($expected), 'note']));
        $fixture->flush();
        static::assertSame($expected + ['note' => null], $fixture->stored('new', [...array_keys($expected), 'note']));
    }

    #[DataProvider('backends')]
    public function test_updates_on_an_absent_row_do_not_affect_a_later_insert(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $rows->withKey('new')->update(
            new RowChanges()
                ->set('status', 'existing')
                ->increment('units', 10)
                ->incrementJsonKey('payload', 'count', 1),
        );
        $row = $rows->withKey('new');
        $row->insert(new RowChanges()->increment('units', 2)->set('event_count', 1));
        $columns = ['units', 'status', 'payload'];
        static::assertSame(['units' => 2], $row->get($columns));
        $fixture->flush();
        static::assertSame(['units' => 2, 'status' => null, 'payload' => null], $fixture->stored('new', $columns));
    }

    #[DataProvider('backends')]
    public function test_updates_only_affect_the_existing_branch_of_an_upsert_or_reconciliation(string $backend): void
    {
        $columns = ['status', 'payload', 'note'];
        $existing = ['status' => 'edited', 'payload' => ['count' => 2], 'note' => 'saved'];
        foreach (['upsert', 'reconcile'] as $operation) {
            $fixture = $this->fixture($backend, batched: true);
            $rows = $fixture->rows;
            $rows->withKey('old')->insert(['status' => 'old', 'payload' => ['count' => 1]]);
            $fixture->flush();

            $desired = [];
            foreach (['old', 'new'] as $id) {
                $row = $rows->withKey($id);
                $row->update(new RowChanges()->set('status', 'edited')->incrementJsonKey('payload', 'count', 1));
                if ('upsert' === $operation) {
                    $row->upsert(['note' => 'saved']);
                } else {
                    $desired[] = new MappedRow(['id' => $id], ['note' => 'saved']);
                }
            }
            if ('reconcile' === $operation) {
                $rows->reconcileRows($desired);
            }

            static::assertSame($existing, $rows->withKey('old')->get($columns));
            static::assertSame(['note' => 'saved'], $rows->withKey('new')->get($columns));
            $fixture->flush();
            static::assertSame($existing, $fixture->stored('old', $columns));
            static::assertSame(
                ['status' => null, 'payload' => null, 'note' => 'saved'],
                $fixture->stored('new', $columns),
            );
        }
    }

    #[DataProvider('backends')]
    public function test_skipped_insert_defaults_do_not_evaluate_against_earlier_writes(string $backend): void
    {
        $stock = $this->stock($backend);
        $stock->seed(['id' => 'item', 'units' => 1, 'event_count' => 0]);
        $row = $stock->rows->withKey('item');
        $row->update(['event_count' => PHP_INT_MAX]);
        $row->insertIfAbsent(new RowChanges()->set('units', 0)->increment('event_count', 1));
        $stock->flush();
        static::assertSame(['event_count' => PHP_INT_MAX], $stock->stored('item', ['event_count']));

        $fixture = $this->fixture($backend, batched: true);
        $item = $fixture->rows->withKey('item');
        $item->delete();
        $item->insert(['payload' => ['key' => 'value']]);
        $item->insertIfAbsent(new RowChanges()->appendJsonValue('payload', 1));
        $fixture->flush();
        static::assertSame(['payload' => ['key' => 'value']], $fixture->stored('item', ['payload']));
    }

    #[DataProvider('writeModels')]
    public function test_upsert_preserves_replacement_and_discards_the_old_values(string $backend, bool $batched): void
    {
        $fixture = $this->fixture($backend, batched: $batched);
        $ids = $batched ? ['batched'] : ['strict', 'optional'];
        foreach ($ids as $id) {
            $fixture->seed(['id' => $id, 'status' => 'old', 'note' => 'discard']);
            $row = $fixture->rows->withKey($id);
            if ($batched) {
                $row->delete();
                $row->insert(['status' => 'new']);
                $row->upsert();
            } else {
                if ('strict' === $id) {
                    $row->delete();
                } else {
                    $row->deleteIfPresent();
                }
                $row->insert()->setColumn('status', 'new')->upsert();
            }
            static::assertSame(['status' => 'new'], $row->get(['status', 'note']));
        }
        $fixture->flush();
        foreach ($ids as $id) {
            static::assertSame(['status' => 'new', 'note' => null], $fixture->stored($id, ['status', 'note']));
        }
    }

    #[DataProvider('writeModels')]
    public function test_deletion_then_upsert_requires_a_stored_row_only_on_optimistic_rows(
        string $backend,
        bool $batched,
    ): void {
        $fixture = $this->fixture($backend, batched: $batched);
        $row = $fixture->rows->withKey('missing');
        $row->delete();
        if ($batched) {
            $row->upsert(['status' => 'new']);
        } else {
            $row->upsert()->setColumn('status', 'new');
            $this->expectException(ConcurrencyException::class);
        }
        $fixture->flush();
        static::assertSame(['status' => 'new'], $fixture->stored('missing', ['status']));
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_do_not_replace_an_earlier_update(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'row', 'status' => 'old', 'note' => 'keep']);
        $row = $fixture->rows->withKey('row');
        $row->update(['status' => 'changed']);
        $row->insertIfAbsent(['status' => 'default', 'note' => 'default']);
        $expected = ['status' => 'changed', 'note' => 'keep'];
        static::assertSame($expected, $row->get(['status', 'note']));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('row', ['status', 'note']));
    }

    #[DataProvider('backends')]
    public function test_list_edits_before_insert_if_absent_update_the_stored_list(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('doc')->insert(['payload' => ['old']]);
        $fixture->flush();

        $row = $fixture->rows->withKey('doc');
        $row->update(new RowChanges()->appendJsonValue('payload', 'added'));
        $row->insertIfAbsent(new RowChanges()->appendJsonValue('payload', 'default'));
        static::assertSame(['payload' => ['old', 'added']], $row->get(['payload']));
        $fixture->flush();
        static::assertSame(['payload' => ['old', 'added']], $fixture->stored('doc', ['payload']));

        $missing = $fixture->rows->withKey('missing');
        $missing->update(new RowChanges()->appendJsonValue('payload', 'added'));
        $missing->insertIfAbsent();
        $fixture->flush();
        static::assertSame(['payload' => null], $fixture->stored('missing', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_only_updates_after_the_creation_of_a_missing_row_take_effect(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $row = $fixture->rows->withKey('missing');
        $row->update(['status' => 'ignored']);
        $row->insertIfAbsent(['status' => 'default']);
        $row->update(['note' => 'later']);
        $fixture->flush();
        static::assertSame(['status' => 'default', 'note' => 'later'], $fixture->stored('missing', ['status', 'note']));
    }

    #[DataProvider('backends')]
    public function test_an_optimistic_upsert_preserves_an_earlier_insert_conflict(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $row = $fixture->rows->withKey('late');
        $row->insert();
        $row->delete();
        $row->upsert()->setColumn('status', 'new');
        $fixture->seed(['id' => 'late', 'status' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_disabling_merging_preserves_the_insert_conflict_after_a_delete(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->newRows(mergeWrites: false);
        $row = $rows->withKey('late');
        $row->insert();
        $row->insertIfAbsent(['status' => 'default']);
        static::assertCount(2, $rows->updatePlan()->rowUpdates);
        $row->delete();
        $fixture->seed(['id' => 'late', 'status' => 'concurrent']);
        try {
            $fixture->flush($rows);
            static::fail('The insert must still detect an occupied key.');
        } catch (ConcurrencyException) {
            static::assertSame(['status' => 'concurrent'], $fixture->stored('late', ['status']));
        }

        $row->upsert(['status' => 'new']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function deletions(): iterable
    {
        $prefixes = [
            [],
            ['delete'],
            ['delete', 'update'],
            ['update'],
            ['insert'],
            ['insert', 'update'],
            ['insert', 'update', 'upsert', 'insertIfAbsent'],
            ['insert', 'delete'],
            ['insert', 'delete', 'update'],
            ['insertIfAbsent'],
            ['upsert'],
            ['reconcile'],
            ['delete', 'reconcile'],
            ['update', 'insertIfAbsent'],
            ['upsert', 'insertIfAbsent'],
            ['insertIfAbsent', 'update'],
            ['insertIfAbsent', 'upsert'],
            ['delete', 'insertIfAbsent'],
            ['delete', 'upsert'],
            ['delete', 'insert'],
            ['delete', 'insert', 'upsert'],
            ['delete', 'insert', 'insertIfAbsent'],
            ['update', 'delete', 'insert'],
        ];
        foreach (self::backends() as $name => [$backend]) {
            foreach ($prefixes as $prefix) {
                foreach ([false, true] as $stored) {
                    $label = implode(' ', [...$prefix, 'delete', $stored ? 'present' : 'absent']);
                    yield "$name $label" => [$backend, $prefix, $stored];
                }
            }
        }
    }

    /** @param list<string> $prefix */
    #[DataProvider('deletions')]
    public function test_batched_delete_cancels_a_strict_insert_or_removes_the_stored_row(
        string $backend,
        array $prefix,
        bool $stored,
    ): void {
        $fixture = $this->fixture($backend, batched: true);
        $row = $fixture->rows->withKey('item');
        foreach ($prefix as $operation) {
            match ($operation) {
                'update' => $row->update(['status' => 'changed']),
                'insert' => $row->insert(['status' => 'created']),
                'insertIfAbsent' => $row->insertIfAbsent(['status' => 'default']),
                'upsert' => $row->upsert(['status' => 'saved']),
                'reconcile' => $fixture->rows->reconcileRows([new MappedRow(['id' => 'item'], ['status' => 'saved'])]),
                'delete' => $row->delete(),
            };
        }
        $row->delete();
        if ($stored) {
            $fixture->seed(['id' => 'item', 'status' => 'original']);
        }
        static::assertNull($row->get());
        static::assertSame([null], $fixture->rows->getMany(['item']));
        $cancelled = 'insert' === ($prefix[0] ?? null);
        static::assertSame(!$cancelled, $fixture->rows->hasPendingChanges());
        if (!in_array('reconcile', $prefix, true)) {
            static::assertSame(
                $cancelled ? [] : ['delete'],
                array_column($fixture->rows->updatePlan()->ordered, 'mode'),
            );
        }
        $fixture->flush();
        $expected = $cancelled && $stored ? ['status' => 'original'] : false;
        static::assertSame($expected, $fixture->stored('item', ['status']));
        static::assertSame($expected ?: null, $fixture->rows->withKey('item')->get(['status']));
    }

    #[DataProvider('backends')]
    public function test_deletion_compacts_interleaved_keys_without_changing_a_captured_plan(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'removed', 'status' => 'draft']);
        $fixture->seed(['id' => 'cancelled', 'status' => 'original']);
        $rows = $fixture->rows;
        $rows->withKey('cancelled')->insert(['status' => 'new']);
        $rows->withKey('removed')->update(['status' => 'obsolete']);
        $rows->withKey('kept')->upsert(['status' => 'saved']);
        $rows->withKey('cancelled')->update(new RowChanges()->appendJsonValue('payload', 1));
        $snapshot = $rows->updatePlan();

        $rows->withKey('cancelled')->delete();
        $rows->withKey('removed')->delete();
        static::assertSame(
            [null, ['status' => 'saved'], null],
            $rows->getMany(['cancelled', 'kept', 'removed'], ['status']),
        );
        $plan = $rows->updatePlan();
        static::assertCount(2, $plan->ordered);
        static::assertTrue(array_is_list($plan->ordered));
        static::assertSame($plan->rowUpdates, $plan->ordered);
        $fixture->flush();
        static::assertSame(['status' => 'original'], $fixture->stored('cancelled', ['status']));
        static::assertFalse($fixture->stored('removed'));
        static::assertSame(['status' => 'saved'], $fixture->stored('kept', ['status']));
        static::assertSame(['insert', 'update', 'upsert'], array_column($snapshot->ordered, 'mode'));
        static::assertSame([1], $snapshot->rowUpdates[0]->setColumns['payload']);
        static::assertSame($snapshot->rowUpdates, $snapshot->ordered);
    }

    #[DataProvider('backends')]
    public function test_separate_handles_keep_updates_out_of_insert_defaults(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'status' => 'old', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $fixture->rows->withKey($id)->update(['status' => 'changed']);
            $fixture
                ->rows
                ->withKey($id)
                ->insertIfAbsent(
                    new RowChanges()
                        ->set('note', 'default')
                        ->mergeJsonObject('payload', ['count' => 1])
                        ->incrementJsonKey('payload', 'count', 1),
                );
        }
        $fixture->flush();
        static::assertSame(
            [
                ['status' => 'changed', 'note' => 'keep', 'payload' => null],
                ['status' => null, 'note' => 'default', 'payload' => ['count' => 2]],
            ],
            $fixture->rows->getMany(['existing', 'new'], ['status', 'note', 'payload']),
        );
    }

    public function test_a_skipped_conditional_assignment_allows_a_declared_database_default(): void
    {
        $fixture = $this->fixture(
            'postgres',
            columnTypes: [
                'note' => new ColumnDefinition('note', type: 'text', defaultExpression: "'initial'"),
            ],
            batched: true,
        );
        $fixture
            ->rows
            ->withKey('new')
            ->upsert(new RowChanges()->set('note', 'changed', when: RowCondition::equals('status', 'open')));
        $fixture->flush();
        static::assertSame(['note' => 'initial'], $fixture->stored('new', ['note']));
    }

    #[DataProvider('backends')]
    public function test_updates_before_insert_if_absent_only_apply_on_conflict(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('existing')->insert(['status' => 'old', 'note' => 'keep', 'payload' => ['a']]);
        $fixture->flush();
        foreach (['new', 'existing'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->update(new RowChanges()->set('status', 'changed')->appendJsonValue('payload', 'b'));
            $row->insertIfAbsent(new RowChanges()->set('note', 'default')->appendJsonValue('payload', 'c'));
        }
        $columns = ['status', 'note', 'payload'];
        $expected = ['status' => 'changed', 'note' => 'keep', 'payload' => ['a', 'b']];
        static::assertSame(
            [$expected, ['note' => 'default', 'payload' => ['c']]],
            $fixture->rows->getMany(['existing', 'new'], $columns),
        );
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('existing', $columns));
        static::assertSame(
            ['status' => null, 'note' => 'default', 'payload' => ['c']],
            $fixture->stored('new', $columns),
        );
    }

    #[DataProvider('backends')]
    public function test_rejected_updates_leave_insert_defaults_unchanged(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->insertIfAbsent(['status' => 'initial', 'note' => 'default']);
            $before = $fixture->rows->updatePlan();
            foreach ([
                fn() => $row->update(new RowChanges()->appendJsonValue('status', 1)),
                fn() => $row->update(['status' => 'partial', 'unknown' => 'invalid']),
                fn() => $row->update(new RowChanges()->set(
                    'note',
                    'invalid',
                    when: RowCondition::atLeast('status', 1),
                )),
                fn() => $row->update(new RowChanges()->set(
                    'note',
                    'invalid',
                    when: RowCondition::any(
                        RowCondition::equals('status', 'initial'),
                        RowCondition::not(RowCondition::lessThan('note', 1)),
                    ),
                )),
            ] as $invalid) {
                try {
                    $invalid();
                    static::fail('Expected invalid update to be rejected.');
                } catch (\InvalidArgumentException) {
                    static::assertEquals($before, $fixture->rows->updatePlan());
                }
            }
        }
        $fixture->flush();
        static::assertSame(['note' => 'keep'], $fixture->stored('existing', ['note']));
        static::assertSame(['status' => 'initial', 'note' => 'default'], $fixture->stored('new', ['status', 'note']));
    }

    #[DataProvider('backends')]
    public function test_missing_required_conditional_assignment_is_rejected_before_flush(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: ['note' => new ColumnDefinition('note', type: 'text')],
            batched: true,
        );
        $fixture->seed(['id' => 'existing', 'status' => 'open', 'note' => 'old']);
        $row = $fixture->rows->withKey('existing');
        $changes = new RowChanges()->set('note', 'changed', when: RowCondition::equals('status', 'open'));
        try {
            $row->upsert($changes);
            static::fail('A conflicting row cannot supply the required insert value.');
        } catch (\LogicException $exception) {
            static::assertStringContainsString('note', $exception->getMessage());
            static::assertFalse($fixture->rows->hasPendingChanges());
        }
        $row->upsert($changes, onInsert: ['note' => 'initial']);
        $fixture->flush();
        static::assertSame(['note' => 'changed'], $fixture->stored('existing', ['note']));
    }

    #[DataProvider('backends')]
    public function test_upsert_initializes_only_inserted_rows_before_applying_the_common_changes(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'present', 'status' => 'old', 'note' => 'keep']);
        $fixture->seed(['id' => 'checked', 'status' => 'old', 'note' => 'keep']);
        foreach (['new', 'present'] as $id) {
            $fixture->rows->withKey($id)->upsert(
                new RowChanges()->set(
                    'status',
                    'changed',
                    when: RowCondition::equals('status', 'old'),
                )->appendJsonValue('payload', 2),
                onInsert: ['note' => 'default', 'status' => 'created', 'payload' => [1]],
            );
        }
        $fixture->rows->withKey('checked')->upsert(
            new RowChanges()->set('status', 'changed', when: RowCondition::equals('status', 'old')),
            onInsert: ['note' => 'default'],
        );
        $columns = ['status', 'note', 'payload'];
        $expected = [
            ['status' => 'created', 'note' => 'default', 'payload' => [1, 2]],
            ['status' => 'changed', 'note' => 'keep', 'payload' => [2]],
            ['status' => 'changed', 'note' => 'keep', 'payload' => null],
        ];
        $keys = ['new', 'present', 'checked'];
        static::assertSame($expected, $fixture->rows->getMany($keys, $columns));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, $columns));
    }

    #[DataProvider('backends')]
    public function test_updates_follow_insert_defaults_on_both_branches(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->insertIfAbsent(['note' => 'default']);
            $row->update(['status' => 'changed']);
        }
        $fixture->flush();
        static::assertSame(
            [['note' => 'default', 'status' => 'changed'], ['note' => 'keep', 'status' => 'changed']],
            $fixture->rows->getMany(['new', 'existing'], ['note', 'status']),
        );
    }

    #[DataProvider('backends')]
    public function test_skipped_required_increment_starts_at_zero_without_masking_a_conflict(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: ['units' => new ColumnDefinition('units', type: 'integer')],
            batched: true,
        );
        $fixture->seed(['id' => 'existing', 'status' => 'open', 'units' => 2]);
        foreach (['new', 'existing', 'strict'] as $id) {
            $row = $fixture->rows->withKey($id);
            $changes = new RowChanges()->increment('units', 1, when: RowCondition::equals('status', 'open'));
            if ('strict' === $id) {
                $row->insert($changes);
            } else {
                $row->upsert($changes);
            }
        }
        $expected = [['units' => 0], ['units' => 3], ['units' => 0]];
        static::assertSame($expected, $fixture->rows->getMany(['new', 'existing', 'strict'], ['units']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['new', 'existing', 'strict'], ['units']));
    }

    public function test_skipped_first_increment_leaves_a_declared_database_default_intact(): void
    {
        $fixture = $this->fixture(
            'postgres',
            columnTypes: [
                'units' => new ColumnDefinition('units', type: 'integer', defaultExpression: '12'),
            ],
            batched: true,
        );
        $row = $fixture->rows->withKey('item');
        $row->upsert(new RowChanges()->increment('units', 1, when: RowCondition::equals('status', 'open')));
        static::assertSame(['units' => 12], $row->get(['units']));
        $fixture->flush();
        static::assertSame(['units' => 12], $fixture->stored('item', ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_long_chain_of_conditions_reuses_preceding_increment_results(string $backend): void
    {
        $fixture = $this->stock($backend);
        $row = $fixture->rows->withKey('item');
        $changes = new RowChanges()->increment('units', 1)->set('event_count', 0);
        for ($i = 1; $i <= 32; ++$i) {
            $changes = $changes->increment('units', 1, when: RowCondition::atLeast('units', $i));
        }
        $row->upsert($changes);
        static::assertSame(['units' => 33], $row->get(['units']));
        $fixture->seed(['id' => 'item', 'units' => 2, 'event_count' => 0]);
        $fixture->flush();
        static::assertSame(['units' => 35], $fixture->stored('item', ['units']));
    }

    #[DataProvider('backends')]
    public function test_an_upsert_after_insert_if_absent_preserves_existing_values_and_extends_defaults(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('existing')->insert(['status' => 'old', 'payload' => ['a']]);
        $fixture->flush();
        foreach (['existing', 'new'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->insertIfAbsent(['status' => 'new', 'payload' => []]);
            $row->upsert(new RowChanges()->addJsonValueIfAbsent('payload', 'b')->set(
                'note',
                'changed',
                when: RowCondition::equals('status', 'old'),
            ));
        }
        $columns = ['status', 'payload', 'note'];
        static::assertSame(
            ['status' => 'old', 'payload' => ['a', 'b'], 'note' => 'changed'],
            $fixture->rows->withKey('existing')->get($columns),
        );
        $fixture->flush();
        static::assertSame(
            ['status' => 'old', 'payload' => ['a', 'b'], 'note' => 'changed'],
            $fixture->stored('existing', $columns),
        );
        static::assertSame(['status' => 'new', 'payload' => ['b'], 'note' => null], $fixture->stored('new', $columns));
    }

    #[DataProvider('backends')]
    public function test_list_edits_initialize_null_and_skip_missing_rows(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'empty', 'payload' => null]);
        $fixture
            ->rows
            ->withKey('empty')
            ->update(
                new RowChanges()
                    ->appendJsonValue('payload', null)
                    ->addJsonValueIfAbsent('payload', null),
            );
        $fixture->rows->withKey('missing')->update(['payload' => new AppendJsonValue('ignored')]);
        $fixture
            ->rows
            ->withKey('removed')
            ->insert(
                new RowChanges()
                    ->appendJsonValue('payload', 1)
                    ->removeJsonValue('payload', 1),
            );
        $fixture->flush();
        static::assertSame(['payload' => [null]], $fixture->stored('empty', ['payload']));
        static::assertSame(['payload' => []], $fixture->stored('removed', ['payload']));
        static::assertFalse($fixture->stored('missing'));
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_apply_again_after_a_delete_or_exclusion_from_reconciliation(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('excluded')->upsert(['status' => 'old']);
        $rows->reconcileRows([new MappedRow(['id' => 'kept'], ['status' => 'kept'])]);
        $rows->withKey('removed')->insertIfAbsent(['status' => 'old']);
        $rows->withKey('removed')->delete();

        foreach (['kept', 'excluded', 'removed'] as $id) {
            $rows->withKey($id)->insertIfAbsent(['status' => 'default']);
        }
        $writes = array_count_values(array_column($rows->updatePlan()->rowUpdates, 'mode'));
        static::assertSame(2, $writes['insertIfAbsent'] ?? 0);
        $fixture->flush();
        static::assertSame(['status' => 'kept'], $fixture->stored('kept', ['status']));
        static::assertSame(['status' => 'default'], $fixture->stored('excluded', ['status']));
        static::assertSame(['status' => 'default'], $fixture->stored('removed', ['status']));
    }

    #[DataProvider('backends')]
    public function test_insert_if_absent_keeps_a_concurrent_insert_and_composes_initial_values(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        foreach (['new', 'taken'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->insertIfAbsent(new RowChanges()->appendJsonValue('payload', 'first')->set(
                    'status',
                    'ready',
                    when: RowCondition::equals('payload', ['first']),
                ));
        }
        foreach (['new', 'taken'] as $id) {
            $fixture->rows->withKey($id)->insertIfAbsent(['status' => 'ignored']);
        }
        static::assertCount(2, $fixture->rows->updatePlan()->rowUpdates);
        $fixture->seed(['id' => 'taken', 'status' => 'original', 'payload' => 'memory' === $backend ? [] : '[]']);
        $expected = [['status' => 'original', 'payload' => []], ['status' => 'ready', 'payload' => ['first']]];
        $columns = ['status', 'payload'];
        static::assertSame($expected, $fixture->rows->getMany(['taken', 'new'], $columns));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['taken', 'new'], $columns));
    }

    #[DataProvider('backends')]
    public function test_list_edits_compare_whole_json_values_and_keep_order(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $expected = [];
        foreach (['a', 'b'] as $id) {
            $fixture->rows->withKey($id)->insert(['payload' => [1, '1', 1, null, ['a' => 1, 'b' => 2]]]);
        }
        $fixture->flush();
        foreach (['a', 'b'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->update(
                new RowChanges()
                    ->removeJsonValue('payload', 1.0)
                    ->addJsonValueIfAbsent('payload', ['b' => 2, 'a' => 1])
                    ->addJsonValueIfAbsent('payload', ['a' => 1])
                    ->appendJsonValue('payload', [$id])
                    ->appendJsonValue('payload', [$id])
                    ->removeJsonValue('payload', null),
            );
            $expected[$id] = ['payload' => ['1', ['a' => 1, 'b' => 2], ['a' => 1], [$id], [$id]]];
            static::assertSame($expected[$id], $row->get(['payload']));
        }
        $fixture->flush();
        foreach ($expected as $id => $values) {
            static::assertSame($values, $fixture->stored($id, ['payload']));
        }
    }

    #[DataProvider('backends')]
    public function test_creation_conditions_see_previous_writes_and_upserts_use_the_current_row(string $backend): void
    {
        $fixture = $this->stock($backend);
        foreach (['insert', 'new', 'existing'] as $id) {
            $row = $fixture->rows->withKey($id);
            $changes = new RowChanges()
                ->set('note', 'known', when: RowCondition::equals('id', $id))
                ->increment('units', 2)
                ->increment('event_count', 1, when: RowCondition::atLeast('units', 2))
                ->set('status', 'large', when: RowCondition::atLeast('units', 4))
                ->appendJsonValue('payload', 'added');
            if ('insert' === $id) {
                $row->insert($changes);
            } else {
                $row->upsert($changes);
            }
            static::assertSame(
                ['note' => 'known', 'event_count' => 1, 'payload' => ['added']],
                $row->get(['note', 'event_count', 'payload']),
            );
        }
        $fixture->seed([
            'id' => 'existing',
            'units' => 3,
            'event_count' => 8,
            'payload' => 'memory' === $backend ? ['old'] : '["old"]',
        ]);
        $fixture->flush();
        static::assertSame(
            ['note' => 'known', 'units' => 5, 'event_count' => 9, 'status' => 'large', 'payload' => ['old', 'added']],
            $fixture->stored('existing', ['note', 'units', 'event_count', 'status', 'payload']),
        );
        foreach (['insert', 'new'] as $id) {
            static::assertSame(
                ['note' => 'known', 'units' => 2, 'event_count' => 1, 'payload' => ['added']],
                $fixture->stored($id, ['note', 'units', 'event_count', 'payload']),
            );
        }
    }

    #[DataProvider('backends')]
    public function test_json_object_writes_merge_top_level_keys_and_use_each_rows_operands(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $original = ['nested' => ['old' => true], 'keep' => [1, 2]];
        foreach (['a', 'b'] as $id) {
            $rows->withKey($id)->insert(['payload' => $original]);
        }
        $fixture->flush();

        $empty = new \stdClass();
        $expected = [];
        foreach (['a' => '0', 'b' => 'key.with "quotes"'] as $id => $key) {
            $delta = 'a' === $id ? -5 : 2;
            $row = $rows->withKey($id);
            $row->update(
                new RowChanges()
                    ->mergeJsonObject('payload', (object) [$key => 4, 'reason' => 'previous'])
                    ->mergeJsonObject('payload', ['nested' => $empty, 'reason' => null])
                    ->incrementJsonKey('payload', $key, $delta),
            );
            $expected[$id] = [
                'payload' => ['keep' => [1, 2], 'nested' => new \stdClass(), 'reason' => null, $key => 4 + $delta],
            ];
            static::assertEquals($expected[$id], $row->get(['payload']));
        }
        $empty->late = true;
        $fixture->flush();
        foreach ($expected as $id => $document) {
            static::assertEquals($document, $fixture->stored($id, ['payload']));
        }
    }

    #[DataProvider('backends')]
    public function test_json_counters_combine_only_exact_sums_for_the_same_property(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('a')->insert(['payload' => ['x' => 4, 'y' => 5]]);
        $rows->withKey('b')->insert(['payload' => ['x' => -1]]);
        $fixture->flush();

        $a = $rows->withKey('a');
        $a->update(
            new RowChanges()
                ->incrementJsonKey('payload', 'x', 2)
                ->incrementJsonKey('payload', 'x', 3),
        );
        $a->update(['payload' => new IncrementJsonKey('x', -1)]);
        $a->update(['payload' => new IncrementJsonKey('y', 3)]);
        $b = $rows->withKey('b');
        $b->update(['payload' => new IncrementJsonKey('x', PHP_INT_MAX)]);
        $b->update(['payload' => new IncrementJsonKey('x', 1)]);

        $expected = [['payload' => ['x' => 8, 'y' => 8]], ['payload' => ['x' => PHP_INT_MAX]]];
        static::assertCount(4, $rows->updatePlan()->ordered);
        static::assertSame($expected, $rows->getMany(['a', 'b'], ['payload']));
        $fixture->flush();
        static::assertSame($expected, $rows->getMany(['a', 'b'], ['payload']));
    }

    /** @return iterable<string, array{string, mixed, int}> */
    public static function invalidJsonCounters(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach ([
                'missing' => (object) [],
                'null' => ['n' => null],
                'string' => ['n' => '3'],
                'fraction' => ['n' => 3.5],
            ] as $label => $base) {
                yield "$name increment $label member" => [$backend, $base, 1];
            }
            yield "$name overflow" => [$backend, ['n' => PHP_INT_MAX], 1];
            yield "$name underflow" => [$backend, ['n' => PHP_INT_MIN], -1];
        }
    }

    #[DataProvider('invalidJsonCounters')]
    public function test_invalid_json_counters_fail_in_the_view_and_at_flush(
        string $backend,
        mixed $base,
        int $delta,
    ): void {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('doc')->insert(['payload' => $base]);
        $fixture->flush();
        $row = $fixture->rows->withKey('doc');
        $row->update(['payload' => new IncrementJsonKey('n', $delta)]);

        try {
            $row->get(['payload']);
            static::fail('A buffered read must reject the invalid document.');
        } catch (\InvalidArgumentException|\OverflowException $exception) {
            $this->expectException('postgres' === $backend ? DriverException::class : $exception::class);
        }
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_json_updates_on_missing_rows_do_not_evaluate_their_expressions(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $missing = $fixture->rows->withKey('doc');
        $missing->update(
            new RowChanges()
                ->mergeJsonObject('payload', ['n' => PHP_INT_MAX])
                ->incrementJsonKey('payload', 'n', 1),
        );
        static::assertNull($missing->get(['payload']));
        $fixture->flush();
        static::assertFalse($fixture->stored('doc'));

        $fixture->rows->withKey('doc')->update(new RowChanges()->mergeJsonObject('payload', ['n' => 1]));
        $fixture->flush();
        static::assertFalse($fixture->stored('doc'));
    }

    public function test_json_writes_reject_invalid_operands_before_registering_work(): void
    {
        $rows = $this->fixture(batched: true)->rows;
        $row = $rows->withKey('doc');
        foreach ([
            fn() => $row->update(new RowChanges()->appendJsonValue('status', 1)),
            fn() => $row->update(new RowChanges()->removeJsonValue('payload', "bad\0value")),
            fn() => $row->update(new RowChanges()->addJsonValueIfAbsent('payload', INF)),
            fn() => $row->update(new RowChanges()->mergeJsonObject('payload', [])),
            fn() => $row->update(new RowChanges()->mergeJsonObject('payload', [1, 2])),
            fn() => $row->update(new RowChanges()->incrementJsonKey('payload', "bad\0key", 1)),
            fn() => $row->update(new RowChanges()->incrementJsonKey('status', 'count', 1)),
            fn() => $row->update(new RowChanges()->mergeJsonObject('id', ['id' => 1])),
        ] as $invalidWrite) {
            try {
                $invalidWrite();
                static::fail('Expected an invalid JSON write.');
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }
    }

    #[DataProvider('backends')]
    public function test_json_mutations_use_the_pending_insert_document(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('assigned')->insert(['payload' => ['attempts' => 1, 'source' => 'import']]);
        $rows->withKey('initialized')->insert(
            new RowChanges()
                ->mergeJsonObject('payload', ['attempts' => 4])
                ->incrementJsonKey('payload', 'attempts', 1),
        );
        $rows->withKey('absent')->insert(new RowChanges()->mergeJsonObject('payload', ['attempts' => 0]));
        $rows->withKey('assigned')->update(new RowChanges()
            ->incrementJsonKey('payload', 'attempts', 2)
            ->mergeJsonObject('payload', ['ready' => true]));

        $expected = [
            'assigned' => ['payload' => ['attempts' => 3, 'source' => 'import', 'ready' => true]],
            'initialized' => ['payload' => ['attempts' => 5]],
            'absent' => ['payload' => ['attempts' => 0]],
        ];
        foreach ($expected as $id => $document) {
            static::assertEquals($document, $rows->withKey($id)->get(['payload']));
            static::assertFalse($fixture->stored($id, ['payload']));
        }
        $fixture->flush();
        foreach ($expected as $id => $document) {
            static::assertEquals($document, $fixture->stored($id, ['payload']));
        }
    }

    #[DataProvider('backends')]
    public function test_a_replacement_cannot_increment_the_previous_documents_counter(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('doc')->insert(['payload' => ['attempts' => 2, 'old' => true]]);
        $fixture->flush();
        $new = $fixture->rows->withKey('doc');
        $new->delete();
        try {
            $new->insert(['payload' => new IncrementJsonKey('attempts', 1)]);
            static::fail('A new document needs an initial counter.');
        } catch (\LogicException) {
            static::assertNull($new->get(['payload']));
        }
        $new->insert(
            new RowChanges()
                ->mergeJsonObject('payload', ['attempts' => 0])
                ->incrementJsonKey('payload', 'attempts', 1),
        );
        $fixture->flush();
        static::assertSame(['payload' => ['attempts' => 1]], $fixture->stored('doc', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_json_counters_need_a_base_in_the_creation_instruction(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $counter = ['payload' => new IncrementJsonKey('n', 1)];
        try {
            $rows->withKey('b')->upsert($counter);
            static::fail('A candidate must initialize its JSON counter.');
        } catch (\LogicException) {
            static::assertFalse($rows->hasPendingChanges());
        }
        $rows->withKey('b')->upsert($counter, onInsert: ['payload' => ['n' => 2]]);
        $rows->withKey('c')->update($counter);
        $rows->withKey('c')->insert();
        $rows->withKey('d')->update(new RowChanges()->mergeJsonObject('payload', ['n' => 1]));
        $rows->withKey('d')->upsert();
        $fixture->flush();

        static::assertSame(
            [['payload' => ['n' => 3]], ['payload' => null], ['payload' => null]],
            $rows->getMany(['b', 'c', 'd'], ['payload']),
        );
    }

    #[DataProvider('backends')]
    public function test_conditions_use_earlier_writes_to_other_columns(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'changed', 'status' => 'queued', 'units' => 2, 'event_count' => 0, 'active' => null]);
        $fixture->seed(['id' => 'untouched', 'status' => 'queued', 'units' => 2, 'event_count' => 0, 'active' => null]);
        $rows = $fixture->rows;
        $changed = $rows->withKey('changed');
        $changed->update(
            new RowChanges()
                ->set('status', 'draft')
                ->increment('units', 1, when: RowCondition::equals('status', 'draft'))
                ->set('active', true, when: RowCondition::atLeast('units', 3))
                ->set('status', 'ready'),
        );
        $rows->withKey('untouched')->update(new RowChanges()->increment(
            'units',
            1,
            when: RowCondition::equals('status', 'draft'),
        )->set('active', true, when: RowCondition::atLeast('units', 3)));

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
        $row = $fixture->rows->withKey('row');
        $row->update(
            new RowChanges()
                ->increment('units', 1, when: RowCondition::equals('status', 'draft'))
                ->increment('units', 2),
        );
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
            $row->update(new RowChanges()->increment('units', 1, when: RowCondition::atLeast('units', $minimum)));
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
            ->update(
                new RowChanges()
                    ->increment('units', 1, when: $reset)
                    ->increment('units', 1, when: RowCondition::atLeast('units', 0))
                    ->set('units', 0, when: $reset),
            );

        $fixture->flush();

        static::assertSame(['units' => 0], $fixture->stored('row', ['units']));
    }

    #[DataProvider('backends')]
    public function test_only_a_retained_intermediate_assignment_checks_its_integer_range(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 2_147_483_647, 'event_count' => 0, 'status' => 'reset']);
        $increment = new RowChanges()->increment('units', 1, when: RowCondition::equals('status', 'reset'));
        $row = $fixture->rows->withKey('row');
        $row->update($increment);
        $row->update(['units' => 0]);
        $fixture->flush();
        static::assertSame(['units' => 0], $fixture->stored('row', ['units']));

        $fixture = $this->stock($backend);
        $strict = $fixture->newRows(mergeWrites: false);
        $fixture->seed(['id' => 'row', 'units' => 2_147_483_647, 'event_count' => 0, 'status' => 'reset']);
        $row = $strict->withKey('row');
        $row->update($increment);
        $row->update(['units' => 0]);
        $this->expectException('postgres' === $backend ? DriverException::class : \InvalidArgumentException::class);
        try {
            $fixture->flush($strict);
        } finally {
            static::assertSame(['units' => 2_147_483_647], $fixture->stored('row', ['units']));
        }
    }

    #[DataProvider('backends')]
    public function test_increments_accumulate_on_the_current_row_or_initialize_an_upsert(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'existing', 'units' => 10, 'event_count' => 2, 'note' => 'keep']);
        $rows->withKey('existing')->upsert(['units' => new Increment(5), 'event_count' => new Increment(1)]);
        $rows->withKey('existing')->update(['units' => new Increment(-2), 'event_count' => new Increment(1)]);
        $rows->withKey('new')->upsert(['units' => new Increment(-4), 'event_count' => new Increment(2)]);
        $rows->withKey('new')->update(['units' => new Increment(4)]);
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
    public function test_increments_without_creation_apply_to_existing_rows_and_skip_missing_rows(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a-present', 'units' => -2_147_483_648, 'event_count' => 0]);
        $fixture->rows->withKey('a-present')->update(['units' => new Increment(4_294_967_295)]);
        $fixture->flush();
        static::assertSame(['units' => 2_147_483_647], $fixture->stored('a-present', ['units']));

        $fixture->rows->withKey('a-present')->update(['units' => new Increment(-2)]);
        $fixture->rows->withKey('b-missing')->update(['units' => new Increment(0)]);
        $fixture->flush();
        static::assertSame(['units' => 2_147_483_645], $fixture->stored('a-present', ['units']));
        static::assertFalse($fixture->stored('b-missing', ['units']));
    }

    #[DataProvider('backends')]
    public function test_deletion_discards_increments_and_replacement_starts_at_zero(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 40, 'event_count' => 7]);
        $row = $fixture->rows->withKey('row');
        $row->update(['units' => new Increment(3)]);
        $row->delete();
        $row->upsert(['units' => new Increment(-5), 'event_count' => new Increment(1)]);
        $cancelled = $fixture->rows->withKey('cancelled');
        $cancelled->insert(['units' => new Increment(9), 'event_count' => 0]);
        $cancelled->delete();
        $fixture->flush();

        static::assertSame(['units' => -5, 'event_count' => 1], $fixture->stored('row', ['units', 'event_count']));
        static::assertFalse($fixture->stored('cancelled', ['units']));
    }

    public function test_increment_rejects_keys_nullable_untyped_and_non_integer_columns(): void
    {
        $fixture = $this->fixture(batched: true);
        $definition = new TableDefinition(
            $fixture->tableName,
            columns: [
                new ColumnDefinition('id', type: 'bigint'),
                new ColumnDefinition('nullable', type: 'bigint', nullable: true),
                new ColumnDefinition('untyped', type: 'hstore'),
                new ColumnDefinition('integer', type: 'bigint'),
                new ColumnDefinition('text', type: 'text'),
            ],
            primaryKey: ['id'],
            attributes: [new BatchedRowMapping()],
        );
        $rows = $fixture->adapter->compileRowSet($definition)();
        foreach (['id', 'nullable', 'untyped', 'text', 'missing'] as $column) {
            try {
                $rows->withKey(1)->update([$column => new Increment(1)]);
                static::fail('Expected increment to reject ' . $column);
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }
    }

    public function test_a_failed_increment_in_an_insert_keeps_the_earlier_instruction_intact(): void
    {
        $rows = $this->stock('memory')->rows;
        foreach (['minimum' => PHP_INT_MIN, 'maximum' => PHP_INT_MAX] as $id => $limit) {
            $row = $rows->withKey($id);
            $row->insert(['event_count' => new Increment($limit), 'units' => 0]);
            try {
                $row->insertIfAbsent(
                    new RowChanges()
                        ->set('event_count', $limit)
                        ->increment('event_count', $limit <=> 0)
                        ->set('units', 0),
                );
                static::fail('The insert candidate overflows even if the row is already present.');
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
        $fixture->rows->withKey('existing')->upsert(['units' => new Increment(-3), 'event_count' => new Increment(1)]);

        try {
            $fixture->flush();
            static::fail('The candidate for insertion violates the check.');
        } catch (DriverException $exception) {
            static::assertSame('23514', $exception->getSQLState());
            static::assertSame(['units' => 10], $fixture->stored('existing', ['units']));
        }
        $fixture->unit()->clear();
        $fixture->rows->withKey('existing')->update(['units' => new Increment(-3)]);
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
        bool $protectAbsentKeys,
    ): void {
        $fixture = $this->fixture($backend, protectAbsentKeys: $protectAbsentKeys);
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
        $fixture->rows->withKey('a')->insert(['status' => null, 'units' => new Increment(3)]);
        $fixture->rows->withKey('b')->insert(['note' => 'explicit', 'event_count' => new Increment(9)]);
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
        bool $protectAbsentKeys,
    ): void {
        $fixture = $this->fixture($backend, protectAbsentKeys: $protectAbsentKeys);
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
    public function test_updates_and_deletes_apply_to_rows_present_at_flush(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'update-removed', 'units' => 10, 'event_count' => 1]);
        $fixture->seed(['id' => 'delete-removed', 'units' => 10, 'event_count' => 1]);

        foreach (['new', 'absent', 'removed'] as $suffix) {
            $rows->withKey('update-' . $suffix)->update(['status' => 'archived', 'units' => new Increment(-2)]);
            $rows->withKey('delete-' . $suffix)->delete();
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

        $rows->withKey('update-absent')->update(['status' => 'archived']);
        $rows->withKey('delete-new')->delete();
        $fixture->flush();
        static::assertFalse($fixture->stored('update-absent'));
        static::assertFalse($fixture->stored('delete-new'));
    }

    #[DataProvider('writeModels')]
    public function test_optional_writes_compose_with_local_insertions_and_deletions(
        string $backend,
        bool $batched,
    ): void {
        $fixture = $this->fixture($backend, batched: $batched);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'existing', 'status' => 'old', 'note' => 'discard']);
        $fixture->seed(['id' => 'removed', 'status' => 'old']);
        if ($batched) {
            $rows->withKey('new')->insert();
            $rows->withKey('new')->update(['status' => 'new']);
            $rows->withKey('cancelled')->insert(['status' => 'new']);
            $rows->withKey('cancelled')->delete();
            $rows->withKey('removed')->delete();
            $rows->withKey('removed')->update(['status' => 'ignored']);
            $rows->withKey('existing')->delete();
            $rows->withKey('existing')->insert(['status' => 'replacement']);
            $rows->withKey('missing')->delete();
            $rows->withKey('missing')->upsert(['status' => 'replacement']);
        } else {
            $rows->withKey('new')->insert()->updateIfPresent()->setColumn('status', 'new');
            $rows->withKey('cancelled')->insert()->setColumn('status', 'new')->deleteIfPresent();
            $rows->withKey('removed')->delete()->updateIfPresent()->setColumn('status', 'ignored');
            $rows->withKey('existing')->deleteIfPresent()->insert()->setColumn('status', 'replacement');
            $rows->withKey('missing')->deleteIfPresent()->upsert()->setColumn('status', 'replacement');
        }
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
        $fixture = $this->fixture($backend, protectAbsentKeys: true);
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
