<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class BufferedViewTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_json_object_assignments_compose_in_call_order_and_preserve_numeric_property_names(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'doc']);
        $row = $fixture
            ->rows
            ->withKey('doc')
            ->setColumn('payload', (object) [])
            ->mergeJsonObject('payload', (object) ['0' => 3])
            ->incrementJsonKey('payload', '0', 2)
            ->incrementJsonKey('payload', '0', -1);
        $expected = (object) ['0' => 4];
        static::assertEquals(['payload' => $expected], $row->get(['payload'])->await());
        $fixture->flush();
        static::assertEquals(['payload' => $expected], $fixture->stored('doc', ['payload']));

        $fixture
            ->rows
            ->withKey('doc')
            ->incrementJsonKey('payload', '0', 1)
            ->expectColumnValue('payload', (object) ['0' => 5])
            ->setColumn('payload', ['finished' => true]);
        $fixture->flush();
        static::assertSame(['payload' => ['finished' => true]], $fixture->stored('doc', ['payload']));
    }

    #[DataProvider('backends')]
    public function test_conditional_values_are_visible_in_owner_and_grouped_projections(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $owner = ['tenant' => 'shop', 'owner' => 'order'];
        $key = new MappedKey($owner + ['id' => 'row']);
        $fixture->seed($key->values + ['status' => null, 'note' => 'old']);
        $row = $rows->withKey($key);
        $condition = RowCondition::equals('status', null);
        $row->setColumn('note', 'new', when: $condition);

        static::assertSame([['note' => 'new']], $rows->getMany([$key], ['note'])->await());
        static::assertSame(['note' => 'new'], $rows->rowsForOwner($owner, ['note'])->await()[0]->columns);
        $row->setColumn('note', 'intermediate');
        static::assertSame(['note' => 'intermediate'], $rows->rowsForOwner($owner, ['note'])->await()[0]->columns);
        $row->setColumn('note', 'new', when: $condition);
        static::assertSame(['note' => 'new'], $rows->rowsForOwner($owner, ['note'])->await()[0]->columns);
        $fixture->flush($rows);

        static::assertSame(['note' => 'new'], $fixture->stored($key, ['note']));
    }

    #[DataProvider('backends')]
    public function test_increment_view_respects_assignment_order_and_creation(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 20, 'event_count' => 8]);
        $row = $fixture->rows->withKey('row')->incrementColumn('units', -4)->incrementColumn('event_count', 1);
        static::assertSame(['units' => 16, 'event_count' => 9], $row->get(['units', 'event_count'])->await());

        $row->setColumns(['units' => 10, 'event_count' => 2])->incrementColumn('event_count', -1);
        static::assertSame(['units' => 10, 'event_count' => 1], $row->observe(['units', 'event_count'])->await());
        $new = $fixture
            ->rows
            ->withKey('new')
            ->upsert()
            ->incrementColumn('units', -1)
            ->incrementColumn('event_count', 1);
        static::assertSame(['units' => -1, 'event_count' => 1], $new->get(['units', 'event_count'])->await());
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
        static::assertSame(['status' => 'pending'], $first->get(['status'])->await());
        static::assertSame($firstKey->values, $first->get([])->await());
        static::assertSame('first', $first->get()->await()['id']);
        static::assertSame('draft', $first->get()->await()['note']);
        $missing = [...$owner, 'id' => 'missing'];
        static::assertNull($rows->withKey($missing)->get([])->await());
        static::assertSame([$first->get()->await(), null], $rows->getMany([$firstKey, $missing])->await());
        static::assertSame([$firstKey->values, null], $rows->getMany([$firstKey, $missing], [])->await());
        $all = $rows->rowsForOwner($owner, ['status', 'note'])->await();
        static::assertSame(['first', 'second'], array_map(static fn($row) => $row->key->value('id'), $all));
        static::assertSame(
            [['status' => 'pending', 'note' => 'draft'], ['status' => 'active', 'note' => 'published']],
            array_column($all, 'columns'),
        );
        static::assertEquals($all, $rows->rowsForOwner($owner)->await());
        static::assertEquals($all, $rows->rowsForOwner($owner, null)->await());
        static::assertEquals(
            [new MappedRow($firstKey, []), new MappedRow([...$owner, 'id' => 'second'], [])],
            $rows->rowsForOwner($owner, [])->await(),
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

        static::assertSame(
            ['status' => 'active', 'note' => 'draft'],
            $rows->withKey('keep')->get(['status', 'note'])->await(),
        );
        static::assertSame(['status' => 'new'], $rows->withKey('added')->get(['status', 'version_a'])->await());
        static::assertNull($rows->withKey('remove')->get([])->await());
        static::assertSame(['id' => 'added'], $rows->withKey('added')->get([])->await());
        static::assertSame('added', $rows->withKey('added')->get()->await()['id']);
        static::assertSame(
            ['status' => 'new', 'note' => 'fresh'],
            $rows->withKey('added')->get(['status', 'note'])->await(),
        );
        $keys = new \ArrayIterator(['remove', 'keep', 'added', 'missing', new MappedKey(['id' => 'keep'])]);
        static::assertSame(
            [
                null,
                ['status' => 'active', 'version_a' => null],
                ['status' => 'new'],
                null,
                ['status' => 'active', 'version_a' => null],
            ],
            $rows->getMany($keys, ['status', 'version_a'])->await(),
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

        static::assertSame(['status' => 'pending'], $rows->withKey('present')->get(['status'])->await());
        static::assertNull($rows->withKey('missing')->get()->await());
        static::assertSame(['id' => 'present'], $rows->withKey('present')->get([])->await());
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

        static::assertNull($rows->withKey($missing)->get()->await());
        static::assertSame([['status' => 'updated'], null], $rows->getMany([$present, $missing], ['status'])->await());
        static::assertEquals(
            [new MappedRow($present, ['status' => 'updated'])],
            $rows->rowsForOwner($owner, ['status'])->await(),
        );
        static::assertEquals([$present], $rows->observeKeysForOwner($owner)->await());
        $fixture->flush($rows);
        static::assertFalse($fixture->stored($missing));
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
        static::assertSame(['status' => 'direct'], $rows->rowsForOwner($one->values, ['status'])->await()[0]->columns);
        $all = $rows->rowsForOwner($one)->await();
        static::assertSame(['status' => 'direct', 'note' => 'kept'], $all[0]->columns);
        static::assertEquals($all, $rows->rowsForOwner($one, null)->await());
        static::assertEquals([new MappedRow($oneLine, [])], $rows->rowsForOwner($one, [])->await());

        $newLine = $one->mergedWith(new MappedKey(['id' => 'new']));
        $rows->reconcileForOwner($one->values, [new MappedRow($newLine->values, ['status' => 'from collection'])]);
        $rows->withKey($newLine)->setColumn('note', 'direct again');
        static::assertNull($rows->withKey($oneLine)->get()->await());
        static::assertSame(
            ['status' => 'from collection', 'note' => 'direct again'],
            $rows->withKey($newLine)->get(['status', 'note'])->await(),
        );
        static::assertEquals([new MappedRow($newLine, [])], $rows->rowsForOwner($one, [])->await());
        static::assertSame(['status' => 'other'], $rows->rowsForOwner($two, ['status'])->await()[0]->columns);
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
