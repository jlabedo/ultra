<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\Column;
use Ultra\MappedTable\Increment;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RecordingRowSetStorage;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class BufferedViewTest extends RowSetTestCase
{
    public function test_a_reused_condition_sees_intervening_edits_without_reloading_a_known_row(): void
    {
        $storage = new RecordingRowSetStorage();
        [$rows] = $storage->assemble(batched: true);
        $row = $rows->withKey('local');
        $row->insert(['status' => 'open', 'note' => null]);
        $open = RowCondition::all(RowCondition::equals('status', 'open'), RowCondition::notEquals('note', 'blocked'));
        $row->update(new RowChanges()->set('note', 'accepted', when: $open)->set('status', 'closed')->set(
            'note',
            'overwritten',
            when: $open,
        ));

        static::assertSame(['note' => 'accepted'], $row->get(['note']));
        static::assertSame([['note' => 'accepted']], $rows->getMany(['local'], ['note']));
        static::assertSame(0, $storage->reads);
    }

    public function test_batched_reads_fetch_only_the_original_inputs_or_a_key_to_resolve_presence(): void
    {
        $storage = new RecordingRowSetStorage();
        [$rows] = $storage->assemble(batched: true);
        $copy = $rows->withKey('copy');
        $copy->update(['status' => Column::ref('note')]);
        $copy->update(['note' => 'later']);
        $literal = $rows->withKey('literal');
        $literal->update(['status' => 'done']);
        $rows->withKey('local')->upsert(['status' => null]);

        static::assertNull($copy->get(['status']));
        static::assertNull($literal->get(['status']));
        static::assertSame([['note'], ['id']], $storage->rowProjections);
        static::assertSame([null, ['status' => null], null], $rows->getMany(['literal', 'local', 'copy'], ['status']));
        static::assertSame([['note'], ['id'], ['note']], $storage->rowProjections);
    }

    #[DataProvider('backends')]
    public function test_grouped_reads_combine_stored_sources_and_requested_values_across_keys(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'copy', 'status' => 'old', 'note' => 'source']);
        $fixture->seed(['id' => 'literal', 'status' => 'old']);
        $fixture->seed(['id' => 'stored', 'status' => 'unchanged']);
        $rows = $fixture->rows;
        $rows->withKey('copy')->update(['status' => Column::ref('note')]);
        $rows->withKey('copy')->update(['note' => 'later']);
        $rows->withKey('literal')->update(['status' => 'done']);
        $rows->withKey('missing')->update(['status' => 'done']);
        $rows->withKey('local')->upsert(['status' => null]);

        $keys = ['literal', 'copy', 'missing', 'local'];
        $expected = [['status' => 'done'], ['status' => 'source'], null, ['status' => null]];
        static::assertSame($expected, $rows->getMany($keys, ['status']));
        $keys[] = 'stored';
        $expected[] = ['status' => 'unchanged'];
        static::assertSame($expected, $rows->getMany($keys, ['status']));
        $fixture->flush();
        static::assertSame($expected, $rows->getMany($keys, ['status']));
    }

    #[DataProvider('backends')]
    public function test_a_failure_on_a_hypothetical_row_requires_resolving_presence_before_evaluation(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'present', 'units' => 1, 'event_count' => 1]);
        foreach (['present', 'missing'] as $id) {
            $row = $fixture->rows->withKey($id);
            $row->update(['units' => 'present' === $id ? 4 : 2_147_483_647]);
            $row->insertIfAbsent(['units' => 'missing' === $id ? 4 : 2_147_483_647, 'event_count' => 1]);
            $row->update(['units' => new Increment(1)]);
            static::assertSame(['units' => 5], $row->get(['units']));
        }
        $expected = [['units' => 5], ['units' => 5]];
        static::assertSame($expected, $fixture->rows->getMany(['present', 'missing'], ['units']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany(['present', 'missing'], ['units']));
    }

    #[DataProvider('backends')]
    public function test_repeated_keys_and_plan_snapshots_do_not_share_mutable_json_with_the_buffer(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $rows = $fixture->rows;
        $rows->withKey('a')->insert(['payload' => [(object) []]]);
        $rows->withKey('b')->upsert(['status' => 'ok'], onInsert: ['payload' => [(object) []]]);
        $snapshot = $rows->updatePlan();
        $first = $snapshot->rowUpdates[0]->setColumns;
        $second = $snapshot->ordered[1]->initialValues;
        $first['payload'][0]->changed = true;
        $second['payload'][0]->changed = true;
        $copies = $rows->getMany(['a', 'b', 'a'], ['payload']);
        $copies[0]['payload'][0]->changed = true;
        $expected = ['payload' => [(object) []]];
        static::assertEquals($expected, $copies[1]);
        static::assertEquals($expected, $copies[2]);
        $fixture->flush();
        static::assertEquals([$expected, $expected], $rows->getMany(['a', 'b'], ['payload']));
    }

    #[DataProvider('backends')]
    public function test_a_later_condition_sees_null_for_a_nullable_column_omitted_at_creation(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'present', 'status' => 'old']);
        $keys = ['insert', 'upsert', 'present'];
        $change = new RowChanges()->set('note', 'changed', when: RowCondition::equals('status', null));
        foreach ($keys as $id) {
            $row = $fixture->rows->withKey($id);
            if ('insert' === $id) {
                $row->insert(['note' => 'initial']);
            } else {
                $row->upsert(['note' => 'initial']);
            }
            $row->update($change);
        }

        $expected = [['note' => 'changed'], ['note' => 'changed'], ['note' => 'initial']];
        static::assertSame($expected, $fixture->rows->getMany($keys, ['note']));
        $fixture->flush();
        static::assertSame($expected, $fixture->rows->getMany($keys, ['note']));
    }

    #[DataProvider('backends')]
    public function test_json_object_assignments_compose_in_call_order_and_preserve_numeric_property_names(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'doc']);
        $row = $fixture->rows->withKey('doc');
        $row->update(
            new RowChanges()
                ->set('payload', (object) [])
                ->mergeJsonObject('payload', (object) ['0' => 3])
                ->incrementJsonKey('payload', '0', 2)
                ->incrementJsonKey('payload', '0', -1),
        );
        $expected = (object) ['0' => 4];
        static::assertEquals(['payload' => $expected], $row->get(['payload']));
        $fixture->flush();
        static::assertEquals(['payload' => $expected], $fixture->stored('doc', ['payload']));

        $row = $fixture->rows->withKey('doc');
        $row->update(new RowChanges()->incrementJsonKey('payload', '0', 1));
        $row->update(['payload' => ['finished' => true]]);
        $fixture->flush();
        static::assertSame(['payload' => ['finished' => true]], $fixture->stored('doc', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_conditional_values_are_visible_in_owner_and_grouped_projections(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, batched: true);
        $owner = ['tenant' => 'shop', 'owner' => 'order'];
        $key = new MappedKey($owner + ['id' => 'row']);
        $fixture->seed($key->values + ['status' => null, 'note' => 'old']);
        $row = $rows->withKey($key);
        $condition = RowCondition::equals('status', null);
        $change = new RowChanges()->set('note', 'new', when: $condition);
        $row->update($change);

        static::assertSame([['note' => 'new']], $rows->getMany([$key], ['note']));
        static::assertSame(['note' => 'new'], $rows->rowsForOwner($owner, ['note'])[0]->columns);
        $row->update(['note' => 'intermediate']);
        static::assertSame(['note' => 'intermediate'], $rows->rowsForOwner($owner, ['note'])[0]->columns);
        $row->update($change);
        static::assertSame(['note' => 'new'], $rows->rowsForOwner($owner, ['note'])[0]->columns);
        $fixture->flush($rows);

        static::assertSame(['note' => 'new'], $fixture->stored($key, ['note']));
    }

    #[DataProvider('backends')]
    public function test_increment_view_respects_assignment_order_and_creation(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 20, 'event_count' => 8]);
        $row = $fixture->rows->withKey('row');
        $row->update(
            new RowChanges()
                ->increment('units', -4)
                ->increment('event_count', 1),
        );
        static::assertSame(['units' => 16, 'event_count' => 9], $row->get(['units', 'event_count']));

        $row->update(['units' => 10, 'event_count' => 2]);
        $row->update(new RowChanges()->increment('event_count', -1));
        static::assertSame(['units' => 10, 'event_count' => 1], $row->get(['units', 'event_count']));
        $new = $fixture->rows->withKey('new');
        $new->upsert(
            new RowChanges()
                ->increment('units', -1)
                ->increment('event_count', 1),
        );
        static::assertSame(['units' => -1, 'event_count' => 1], $new->get(['units', 'event_count']));
        static::assertFalse($fixture->stored('new', ['units']));
        $fixture->seed(['id' => 'row', 'units' => 25, 'event_count' => 9]);
        $fixture->seed(['id' => 'new', 'units' => 7, 'event_count' => 4]);

        $fixture->flush();

        static::assertSame(['units' => 10, 'event_count' => 1], $fixture->stored('row', ['units', 'event_count']));
        static::assertSame(['units' => 6, 'event_count' => 5], $fixture->stored('new', ['units', 'event_count']));
    }

    #[DataProvider('backends')]
    public function test_reads_project_committed_values_without_registering_work(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $owner = ['tenant' => 'one', 'owner' => 'order'];
        $firstKey = new MappedKey([...$owner, 'id' => 'first']);
        $fixture->seed([...$owner, 'id' => 'second', 'status' => 'active', 'note' => 'published']);
        $fixture->seed([...$firstKey->values, 'status' => 'pending', 'note' => 'draft']);

        $first = $rows->withKey($firstKey);
        static::assertSame(['status' => 'pending'], $first->get(['status']));
        static::assertSame($firstKey->values, $first->get([]));
        static::assertSame('first', $first->get()['id']);
        static::assertSame('draft', $first->get()['note']);
        $missing = [...$owner, 'id' => 'missing'];
        static::assertNull($rows->withKey($missing)->get([]));
        static::assertSame([$first->get(), null], $rows->getMany([$firstKey, $missing]));
        static::assertSame([$firstKey->values, null], $rows->getMany([$firstKey, $missing], []));
        $all = $rows->rowsForOwner($owner, ['status', 'note']);
        static::assertSame(['first', 'second'], array_map(static fn($row) => $row->key->value('id'), $all));
        static::assertSame(
            [['status' => 'pending', 'note' => 'draft'], ['status' => 'active', 'note' => 'published']],
            array_column($all, 'columns'),
        );
        static::assertEquals($all, $rows->rowsForOwner($owner));
        static::assertEquals($all, $rows->rowsForOwner($owner, null));
        static::assertEquals(
            [new MappedRow($firstKey, []), new MappedRow([...$owner, 'id' => 'second'], [])],
            $rows->rowsForOwner($owner, []),
        );
        static::assertFalse($rows->hasPendingChanges());
    }

    #[DataProvider('backends')]
    public function test_reads_overlay_updates_creations_and_deletions_without_writing_storage(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'keep', 'status' => 'pending', 'note' => 'draft', 'version_a' => null]);
        $fixture->seed(['id' => 'remove', 'status' => 'old']);
        $rows = $fixture->rows;
        $rows->withKey('keep')->setColumn('status', 'active');
        $rows->withKey('remove')->delete();
        $rows->withKey('added')->insert()->setColumns(['status' => 'new', 'note' => 'fresh']);

        static::assertSame(['status' => 'active', 'note' => 'draft'], $rows->withKey('keep')->get(['status', 'note']));
        static::assertSame(['status' => 'new'], $rows->withKey('added')->get(['status', 'version_a']));
        static::assertNull($rows->withKey('remove')->get([]));
        static::assertSame(['id' => 'added'], $rows->withKey('added')->get([]));
        static::assertSame('added', $rows->withKey('added')->get()['id']);
        static::assertSame(['status' => 'new', 'note' => 'fresh'], $rows->withKey('added')->get(['status', 'note']));
        $keys = new \ArrayIterator(['remove', 'keep', 'added', 'missing', new MappedKey(['id' => 'keep'])]);
        static::assertSame(
            [
                null,
                ['status' => 'active', 'version_a' => null],
                ['status' => 'new'],
                null,
                ['status' => 'active', 'version_a' => null],
            ],
            $rows->getMany($keys, ['status', 'version_a']),
        );
        static::assertSame(['status' => 'pending'], $fixture->stored('keep', ['status']));
        static::assertNotFalse($fixture->stored('remove'));
        static::assertFalse($fixture->stored('added'));
    }

    public function test_check_only_expectations_do_not_change_the_read_view(): void
    {
        $fixture = $this->fixture();
        $fixture->seed(['id' => 'present', 'status' => 'pending']);
        $rows = $fixture->rows;
        $rows->withKey('present')->expectColumnValue('status', 'pending');
        $rows->withKey('missing')->expectAbsent();

        static::assertSame(['status' => 'pending'], $rows->withKey('present')->get(['status']));
        static::assertNull($rows->withKey('missing')->get());
        static::assertSame(['id' => 'present'], $rows->withKey('present')->get([]));
        $rows->expectSameRowKeys(['present']);
    }

    public function test_optional_column_batch_validates_later_values_for_an_expected_absent_row(): void
    {
        $row = $this->fixture()->rows->withKey('missing')->expectAbsent()->updateIfPresent();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Mapped key column "id" cannot be written.');
        $row->setColumns(['status' => 'updated', 'id' => 'other']);
    }

    #[DataProvider('backends')]
    public function test_optional_updates_overlay_existing_rows_and_do_not_establish_membership(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $owner = ['tenant' => 'one', 'owner' => 'order'];
        $present = new MappedKey([...$owner, 'id' => 'present']);
        $missing = new MappedKey([...$owner, 'id' => 'missing']);
        $fixture->seed([...$present->values, 'status' => 'old']);

        $rows->withKey($present)->updateIfPresent()->setColumn('status', 'updated');
        $rows->withKey($missing)->updateIfPresent()->setColumn('status', 'updated');

        static::assertNull($rows->withKey($missing)->get());
        static::assertSame([['status' => 'updated'], null], $rows->getMany([$present, $missing], ['status']));
        static::assertEquals(
            [new MappedRow($present, ['status' => 'updated'])],
            $rows->rowsForOwner($owner, ['status']),
        );
        static::assertEquals([$present], $rows->observeKeysForOwner($owner));
        $fixture->flush($rows);
        static::assertFalse($fixture->stored($missing));
    }

    #[DataProvider('backends')]
    public function test_batched_owner_reads_include_direct_inserts_before_and_after_the_first_read(string $backend): void
    {
        [, $rows] = $this->ownedRows($backend, batched: true);
        $one = ['tenant' => 'one', 'owner' => 'order'];
        $two = ['tenant' => 'two', 'owner' => 'order'];
        $first = [...$one, 'id' => 'a'];
        $second = [...$two, 'id' => 'a'];
        $later = [...$two, 'id' => 'b'];

        $rows->withKey($first)->insert();
        $rows->withKey($second)->insert();
        static::assertEquals([new MappedRow($first, [])], $rows->rowsForOwner($one, []));

        $rows->withKey($later)->insert();
        static::assertEquals([new MappedRow($second, []), new MappedRow($later, [])], $rows->rowsForOwner($two, []));
        $rows->clear();
        static::assertSame([], $rows->rowsForOwner($two, []));
    }

    #[DataProvider('backends')]
    public function test_owner_reads_and_direct_reads_share_the_pending_changes(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $one = new MappedKey(['tenant' => 'one', 'owner' => 'order']);
        $two = new MappedKey(['tenant' => 'two', 'owner' => 'order']);
        $oneLine = $one->mergedWith(new MappedKey(['id' => 'line']));
        $twoLine = $two->mergedWith(new MappedKey(['id' => 'line']));
        $fixture->seed([...$oneLine->values, 'status' => 'old', 'note' => 'kept']);
        $fixture->seed([...$twoLine->values, 'status' => 'other']);

        $rows->withKey($oneLine)->setColumn('status', 'direct');
        static::assertSame(['status' => 'direct'], $rows->rowsForOwner($one->values, ['status'])[0]->columns);
        $all = $rows->rowsForOwner($one);
        static::assertSame(['status' => 'direct', 'note' => 'kept'], $all[0]->columns);
        static::assertEquals($all, $rows->rowsForOwner($one, null));
        static::assertEquals([new MappedRow($oneLine, [])], $rows->rowsForOwner($one, []));

        $newLine = $one->mergedWith(new MappedKey(['id' => 'new']));
        $rows->reconcileForOwner($one->values, [new MappedRow($newLine->values, ['status' => 'from collection'])]);
        $rows->withKey($newLine)->setColumn('note', 'direct again');
        static::assertNull($rows->withKey($oneLine)->get());
        static::assertSame(
            ['status' => 'from collection', 'note' => 'direct again'],
            $rows->withKey($newLine)->get(['status', 'note']),
        );
        static::assertEquals([new MappedRow($newLine, [])], $rows->rowsForOwner($one, []));
        static::assertSame(['status' => 'other'], $rows->rowsForOwner($two, ['status'])[0]->columns);
        static::assertSame(['status' => 'old'], $fixture->stored($oneLine, ['status']));
        static::assertFalse($fixture->stored($newLine, ['status']));

        $fixture->flush($rows);
        static::assertFalse($fixture->stored($oneLine, ['status']));
        static::assertSame(
            ['status' => 'from collection', 'note' => 'direct again'],
            $fixture->stored($newLine, ['status', 'note']),
        );
        static::assertFalse($rows->hasPendingChanges());
    }
}
