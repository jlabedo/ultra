<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class MembershipReconciliationTest extends RowSetTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function observedUpdates(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach (['observe', 'presence', 'column', 'membership'] as $check) {
                yield "$name $check" => [$backend, $check];
            }
        }
    }

    #[DataProvider('observedUpdates')]
    public function test_reconciliation_preserves_the_presence_required_by_an_observed_update(
        string $backend,
        string $check,
    ): void {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $row = $rows->withKey('missing')->setColumn('status', 'local');
        match ($check) {
            'observe' => $row->observe([]),
            'presence' => $row->expectPresent(),
            'column' => $row->expectColumnValue('status', 'local'),
            'membership' => $rows->expectSameRowKeys(['missing']),
        };
        $rows->reconcileRows([]);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_observing_a_pending_upsert_does_not_require_a_stored_row_after_reconciliation(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $rows->withKey('new')->upsert()->setColumn('status', 'local')->observe([]);
        $rows->reconcileRows([]);
        $fixture->flush();
        static::assertFalse($fixture->stored('new'));
    }

    #[DataProvider('backends')]
    public function test_insert_if_absent_after_whole_table_reconciliation_replaces_a_late_insert(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->reconcileRows([]);
        $row = $fixture->rows->withKey('late');
        $row->insertIfAbsent(['status' => 'default']);
        static::assertSame(['status' => 'default'], $row->get(['status']));
        $fixture->seed(['id' => 'late', 'status' => 'concurrent']);
        $fixture->flush();
        static::assertSame(['status' => 'default'], $fixture->stored('late', ['status']));
    }

    #[DataProvider('backends')]
    public function test_insert_if_absent_creates_fresh_rows_after_owner_reconciliation(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, batched: true);
        $owner = ['tenant' => 'tenant', 'owner' => 'one'];
        $existing = [...$owner, 'id' => 'existing'];
        $added = [...$owner, 'id' => 'added'];
        $fixture->seed([...$existing, 'status' => 'old']);
        $fixture->seed([...$owner, 'id' => 'removed']);
        $rows->withKey($existing)->update(['status' => 'discarded']);
        $rows->reconcileForOwner($owner, []);
        foreach ([$existing, $added] as $key) {
            $rows->withKey($key)->insertIfAbsent(['status' => 'default']);
        }

        static::assertCount(2, $rows->rowsForOwner($owner));
        static::assertSame(['status' => 'default'], $rows->withKey($existing)->get(['status']));
        static::assertSame(['status' => 'default'], $rows->withKey($added)->get(['status']));
        $fixture->flush($rows);
        static::assertCount(2, $rows->rowsForOwner($owner));
        static::assertSame(['status' => 'default'], $rows->withKey($existing)->get(['status']));
        static::assertSame(['status' => 'default'], $rows->withKey($added)->get(['status']));
    }

    #[DataProvider('backends')]
    public function test_batched_writes_compact_across_reconciliation_of_another_owner(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, batched: true);
        $one = ['tenant' => 'one', 'owner' => 'order'];
        $two = ['tenant' => 'two', 'owner' => 'order'];
        $line = [...$one, 'id' => 'line'];
        $draft = [...$one, 'id' => 'draft'];
        $fixture->seed([...$line, 'status' => 'old']);
        $fixture->seed([...$two, 'id' => 'line']);

        $rows->reconcileForOwner($one, [new MappedRow([...$one, 'id' => 'discarded'], [])]);
        $rows->clear();

        $rows->withKey($line)->update(['status' => 'new']);
        $rows->withKey($draft)->update(['note' => 'absent']);
        $rows->withKey($draft)->insert(['status' => 'temporary']);
        $rows->reconcileForOwner($two, []);
        $rows->withKey($line)->update(['note' => 'done']);
        $rows->withKey($draft)->delete();

        $expected = [new MappedRow($line, ['status' => 'new', 'note' => 'done'])];
        static::assertCount(1, $rows->updatePlan()->rowUpdates);
        static::assertEquals($expected, $rows->rowsForOwner($one));
        static::assertSame([], $rows->rowsForOwner($two));
        $fixture->flush($rows);
        static::assertEquals($expected, $rows->rowsForOwner($one));
        static::assertSame([], $rows->rowsForOwner($two));
    }

    #[DataProvider('backends')]
    public function test_batched_delete_preserves_an_insert_before_reconciliation_of_the_same_owner(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, batched: true);
        $owner = ['tenant' => 'one', 'owner' => 'order'];
        $line = [...$owner, 'id' => 'line'];
        $rows->withKey($line)->insert(['note' => 'kept']);
        $rows->reconcileForOwner($owner, [new MappedRow($line, ['status' => 'new'])]);
        static::assertSame(['note' => 'kept'], $rows->withKey($line)->get(['note']));
        $rows->withKey($line)->delete();

        $plan = $rows->updatePlan();
        static::assertSame(['insert', 'delete'], array_column($plan->rowUpdates, 'mode'));
        static::assertSame($plan->memberships[0], $plan->ordered[1]);
        static::assertSame([], $rows->rowsForOwner($owner));
        $fixture->flush($rows);
        static::assertSame([], $rows->rowsForOwner($owner));
    }

    #[DataProvider('backends')]
    public function test_reconciliation_discards_only_the_preconditions_of_superseded_writes(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'existing', 'status' => 'old', 'note' => 'keep']);
        $rows->withKey('existing')->insert()->setColumn('note', 'discarded');
        $rows->withKey('missing')->delete();
        $rows->reconcileRows([]);
        $rows->reconcileRows([new MappedRow(['id' => 'existing'], ['status' => 'final'])]);
        $fixture->flush();
        static::assertSame(['status' => 'final', 'note' => 'keep'], $fixture->stored('existing', ['status', 'note']));

        $rows->withKey('missing')->expectPresent()->delete();
        $rows->reconcileRows([]);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_reconciliation_keeps_the_absence_observed_through_a_buffered_insert(string $backend): void
    {
        $fixture = $this->fixture($backend, protectAbsentKeys: true);
        $rows = $fixture->rows;
        $rows->withKey('late')->insert()->observe([]);
        $rows->reconcileRows([]);
        $fixture->seed(['id' => 'late']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_invalid_row_during_reconciliation_keeps_all_earlier_writes(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('first')->insert(['status' => 'original']);
        $rows->withKey('last')->update(new RowChanges()->mergeJsonObject('payload', ['edited' => true]));
        $before = $rows->updatePlan();
        try {
            $rows->reconcileRows([
                new MappedRow(['id' => 'first'], ['status' => 'overwritten']),
                new MappedRow(['id' => 'new'], ['status' => 'added']),
                new MappedRow(['id' => 'last'], ['unknown' => 'invalid']),
            ]);
            static::fail('An unknown column must invalidate the entire reconciliation.');
        } catch (\InvalidArgumentException) {
            static::assertEquals($before, $rows->updatePlan());
        }
        $rows->reconcileRows([
            new MappedRow(['id' => 'first'], ['note' => 'retained']),
            new MappedRow(['id' => 'last'], ['status' => 'new']),
        ]);
        $fixture->flush();
        static::assertSame(
            ['status' => 'original', 'note' => 'retained'],
            $fixture->stored('first', ['status', 'note']),
        );
        static::assertSame(['status' => 'new', 'payload' => null], $fixture->stored('last', ['status', 'payload']));
    }

    #[DataProvider('backends')]
    public function test_reconciliation_keeps_increments_only_for_unspecified_columns_of_retained_rows(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: [
                'units' => new ColumnDefinition('units', type: 'integer'),
                'event_count' => new ColumnDefinition('event_count', type: 'bigint', defaultExpression: '0'),
            ],
            batched: true,
        );
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'kept', 'units' => 10, 'event_count' => 1]);
        $fixture->seed(['id' => 'removed', 'units' => 20, 'event_count' => 2]);
        $rows->withKey('kept')->update(
            new RowChanges()
                ->increment('units', 3)
                ->increment('event_count', 2),
        );
        $rows->withKey('removed')->update(new RowChanges()->increment('units', 50));
        $rows->reconcileRows([new MappedRow(['id' => 'kept'], ['units' => 4])]);
        static::assertSame(['units' => 4, 'event_count' => 3], $rows->withKey('kept')->get(['units', 'event_count']));
        static::assertNull($rows->withKey('removed')->get(['units']));

        $fixture->flush();

        static::assertSame(['units' => 4, 'event_count' => 3], $fixture->stored('kept', ['units', 'event_count']));
        static::assertFalse($fixture->stored('removed', ['units']));
    }

    #[DataProvider('backends')]
    public function test_saved_membership_preserves_other_owners_and_unspecified_columns_and_removes_late_rows(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $owner = ['tenant' => 'tenant', 'owner' => 'one'];
        $keep = new MappedKey([...$owner, 'id' => 'keep']);
        $added = new MappedKey([...$owner, 'id' => 'added']);
        $removed = new MappedKey([...$owner, 'id' => 'remove']);
        $late = new MappedKey([...$owner, 'id' => 'late']);
        $outside = new MappedKey(['tenant' => 'tenant', 'owner' => 'two', 'id' => 'keep']);
        $fixture->seed([...$keep->values, 'status' => 'old', 'note' => 'preserved']);
        $fixture->seed($removed->values);
        $fixture->seed([...$outside->values, 'status' => 'outside']);
        $rows->reconcileForOwner($owner, [
            new MappedRow($keep, ['status' => 'updated']),
            new MappedRow($added, ['status' => 'new']),
        ]);
        $fixture->seed($late->values);
        static::assertSame(
            ['status' => 'updated', 'note' => 'preserved'],
            $rows->withKey($keep)->get(['status', 'note']),
        );
        static::assertNull($rows->withKey($removed)->get());
        static::assertNull($rows->withKey($late)->get());
        static::assertSame(
            ['added', 'keep'],
            array_map(static fn(MappedRow $row) => $row->key->value('id'), $rows->rowsForOwner($owner)),
        );
        static::assertSame(['status' => 'old'], $fixture->stored($keep, ['status']));
        $fixture->flush($rows);
        static::assertCount(2, $rows->rowsForOwner($owner));
        static::assertSame(
            ['status' => 'updated', 'note' => 'preserved'],
            $rows->withKey($keep)->get(['status', 'note']),
        );
        static::assertSame(['status' => 'new'], $rows->withKey($added)->get(['status']));
        static::assertSame(['status' => 'outside'], $fixture->stored($outside, ['status']));

        $rows->reconcileForOwner($owner, []);
        $fixture->flush($rows);
        static::assertSame([], $rows->rowsForOwner($owner));
        static::assertNotFalse($fixture->stored($outside));
    }

    public function test_successive_memberships_supersede_writes_and_duplicate_keys_merge_in_input_order(): void
    {
        $fixture = $this->fixture(protectAbsentKeys: true);
        $fixture->seed(['id' => 'existing', 'status' => 'old']);
        $rows = $fixture->rows;
        $rows->withKey('discarded')->expectAbsent();
        $rows->reconcileRows([new MappedRow(new MappedKey(['id' => 'discarded']), ['status' => 'new'])]);
        $rows->reconcileRows([
            new MappedRow(new MappedKey(['id' => 'existing']), ['status' => 'first', 'note' => 'preserved']),
            new MappedRow(new MappedKey(['id' => 'existing']), ['status' => 'last']),
        ]);
        static::assertNull($rows->withKey('discarded')->get());
        static::assertSame(
            ['status' => 'last', 'note' => 'preserved'],
            $rows->withKey('existing')->get(['status', 'note']),
        );
        $fixture->flush();
        $rows->clear();
        static::assertFalse($fixture->stored('discarded'));
        static::assertSame(
            ['status' => 'last', 'note' => 'preserved'],
            $fixture->stored('existing', ['status', 'note']),
        );
    }

    #[DataProvider('backends')]
    public function test_an_empty_successor_cancels_an_unobserved_creation(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->rows->reconcileRows([new MappedRow(new MappedKey(['id' => 'added']), ['status' => 'new'])]);
        $fixture->rows->withKey('inserted')->insert();
        $fixture->rows->reconcileRows([]);
        $fixture->seed(['id' => 'late']);
        $fixture->flush();
        $fixture->rows->clear();
        static::assertFalse($fixture->stored('added'));
        static::assertFalse($fixture->stored('inserted'));
        static::assertFalse($fixture->stored('late'));
    }

    public function test_explicit_operations_override_saved_membership_and_local_absence(): void
    {
        $fixture = $this->fixture(protectAbsentKeys: true);
        $fixture->seed(['id' => 'removed', 'status' => 'old']);
        $rows = $fixture->rows;
        $rows->withKey('removed')->expectColumnValue('status', 'old');
        $rows->reconcileRows([]);
        $rows->withKey('removed')->expectAbsent();
        $rows->withKey('unseen')->expectAbsent();
        $fixture->seed(['id' => 'unseen', 'status' => 'late']);
        $rows->withKey('removed')->insert()->setColumn('status', 'restored');
        $rows->withKey('added')->insert()->setColumn('status', 'new');
        $rows->withKey('added')->delete();
        $rows->expectSameRowKeys(['removed']);
        $fixture->flush();
        $rows->clear();
        static::assertSame(['status' => 'restored'], $rows->withKey('removed')->get(['status']));
        static::assertNull($rows->withKey('added')->get());
        static::assertNull($rows->withKey('unseen')->get());
    }

    public function test_explicit_deletions_remove_keys_from_saved_membership(): void
    {
        $fixture = $this->fixture();
        $fixture->seed(['id' => 'removed', 'status' => 'old']);
        $rows = $fixture->rows;
        $rows->reconcileRows([new MappedRow(new MappedKey(['id' => 'removed']), ['status' => 'updated'])]);
        $rows->withKey('removed')->delete();
        $rows->withKey('added')->upsert()->setColumn('status', 'new');
        $rows->expectSameRowKeys(['added']);
        $fixture->flush();
        $rows->clear();
        static::assertNull($rows->withKey('removed')->get());
        static::assertSame(['status' => 'new'], $rows->withKey('added')->get(['status']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function guardedMemberships(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach (['membership', 'retained column', 'removed column'] as $expectation) {
                yield $backend . ' ' . $expectation => [$backend, $expectation];
            }
        }
    }

    #[DataProvider('guardedMemberships')]
    public function test_reconciliation_preserves_earlier_expectations_before_applying_writes(
        string $backend,
        string $expectation,
    ): void {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'existing', 'status' => 'old']);
        $rows = $fixture->rows;
        if ('membership' === $expectation) {
            $rows->expectSameRowKeys(['existing']);
        } else {
            $rows->withKey('existing')->expectColumnValue('status', 'old');
        }
        $desired = 'removed column' === $expectation ? [] : [new MappedRow(new MappedKey(['id' => 'existing']), [
                'status' => 'saved',
            ])];
        $rows->reconcileRows($desired);
        $rows->expectSameRowKeys('removed column' === $expectation ? [] : ['existing']);
        if ('membership' === $expectation) {
            $fixture->seed(['id' => 'late']);
        } else {
            $fixture->seed(['id' => 'existing', 'status' => 'concurrent']);
        }
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(
                ['status' => 'membership' === $expectation ? 'old' : 'concurrent'],
                $fixture->stored('existing', ['status']),
            );
        }
    }

    /** @return iterable<string, array{string}> */
    public static function localConflicts(): iterable
    {
        yield 'different key set' => ['membership'];
        yield 'presence of a removed row' => ['presence'];
    }

    #[DataProvider('localConflicts')]
    public function test_expectations_must_agree_with_saved_local_membership(string $expectation): void
    {
        $rows = $this->fixture()->rows;
        $rows->reconcileRows([]);
        $this->expectException(ConcurrencyException::class);
        if ('membership' === $expectation) {
            $rows->expectSameRowKeys(['stale']);
        } else {
            $rows->withKey('removed')->expectPresent();
        }
    }

    #[DataProvider('backends')]
    public function test_reconciling_multiple_owners_keeps_empty_results_and_later_writes_distinct(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $one = new MappedKey(['tenant' => 'one', 'owner' => 'order']);
        $two = new MappedKey(['tenant' => 'two', 'owner' => 'order']);
        $oneLine = $one->mergedWith(new MappedKey(['id' => 'line']));
        $twoLine = $two->mergedWith(new MappedKey(['id' => 'line']));
        $twoRemoved = $two->mergedWith(new MappedKey(['id' => 'late']));
        $outside = new MappedKey(['tenant' => 'three', 'owner' => 'order', 'id' => 'line']);
        $fixture->seed([...$oneLine->values, 'status' => 'old']);
        $fixture->seed([...$twoLine->values, 'status' => 'old', 'note' => 'kept']);
        $fixture->seed($twoRemoved->values);
        $fixture->seed([...$outside->values, 'status' => 'outside']);

        $rows->reconcileForOwner($two, []);
        $rows->reconcileForOwner($one, [new MappedRow($oneLine, ['status' => 'superseded'])]);
        $rows->reconcileForOwner($one, []);
        $rows->withKey($twoLine)->upsert()->setColumn('status', 'later');
        $fixture->seed([...$one->values, 'id' => 'late', 'status' => 'late']);

        $plan = $rows->updatePlan();
        static::assertSame([], $plan->memberships[0]->retainedRowKeys);
        static::assertSame([$twoLine], $plan->memberships[1]->retainedRowKeys);
        static::assertNull($plan->memberships[0]->expectedRowKeys);
        static::assertSame([], $rows->rowsForOwner($one));
        $fixture->flush($rows);
        static::assertSame([], $rows->rowsForOwner($one));
        static::assertFalse($fixture->stored($twoRemoved));
        static::assertSame(['status' => 'later', 'note' => 'kept'], $fixture->stored($twoLine, ['status', 'note']));
        static::assertSame(['status' => 'outside'], $fixture->stored($outside, ['status']));
    }

    public function test_an_invalid_owner_reconciliation_leaves_the_previous_overlay_intact(): void
    {
        [, $rows] = $this->ownedRows('memory');
        $owner = new MappedKey(['tenant' => 'one', 'owner' => 'order']);
        $line = $owner->mergedWith(new MappedKey(['id' => 'line']));
        $rows->reconcileForOwner($owner, [new MappedRow($line, ['status' => 'original'])]);

        try {
            $rows->reconcileForOwner($owner, [
                new MappedRow($line, ['status' => 'would overwrite']),
                new MappedRow(new MappedKey(['tenant' => 'other', 'owner' => 'order', 'id' => 'line']), []),
            ]);
            static::fail('A collection only accepts rows of its owner.');
        } catch (\InvalidArgumentException) {
            static::assertSame(['status' => 'original'], $rows->withKey($line)->get(['status']));
            static::assertCount(1, $rows->rowsForOwner($owner));
        }
    }

    #[DataProvider('backends')]
    public function test_owner_reconciliation_can_retain_an_unchanged_item_and_cancel_an_insert(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, protectAbsentKeys: true);
        $owner = new MappedKey(['tenant' => 'one', 'owner' => 'order']);
        $kept = $owner->mergedWith(new MappedKey(['id' => 'kept']));
        $cancelled = $owner->mergedWith(new MappedKey(['id' => 'cancelled']));
        $fixture->seed([...$kept->values, 'status' => 'old']);

        $rows->withKey($kept)->expectColumnValue('status', 'old');
        $rows->withKey($cancelled)->expectAbsent();
        $rows->reconcileForOwner($owner, [new MappedRow($cancelled, ['status' => 'new'])]);
        $rows->withKey($cancelled)->delete();
        $rows->withKey($kept)->upsert()->setColumn('status', 'old');
        $rows->expectSameRowKeysForOwner($owner, [$kept]);

        static::assertSame(
            [$kept->values],
            array_map(static fn(MappedRow $row): array => $row->key->values, $rows->rowsForOwner($owner)),
        );
        $fixture->flush($rows);
        static::assertSame(['status' => 'old'], $fixture->stored($kept, ['status']));
        static::assertFalse($fixture->stored($cancelled, ['status']));
    }
}
