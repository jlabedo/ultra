<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\MappedTable\AppendJsonValue;
use Ultra\MappedTable\RowChanges;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class JsonAppendTest extends RowSetTestCase
{
    #[DataProvider('backends')]
    public function test_a_long_ordered_edit_keeps_the_appends_on_both_sides(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'a', 'payload' => null]);
        $row = $fixture->rows->withKey('a');
        $row->update(['payload' => new AppendJsonValue(['first'])]);
        $changes = new RowChanges();
        for ($i = 0; $i < 1_024; ++$i) {
            $changes = $changes->appendJsonValue('payload', $i);
        }
        $extended = $changes->appendJsonValue('payload', null);
        $row->update($changes);
        $row->update(['payload' => new AppendJsonValue(null)]);
        $fixture->rows->withKey('b')->insert($extended);

        $expected = ['payload' => [['first'], ...range(0, 1_023), null]];
        static::assertCount(2, $fixture->rows->updatePlan()->ordered);
        static::assertSame($expected, $row->get(['payload']));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('a', ['payload']));
        static::assertSame(['payload' => [...range(0, 1_023), null]], $fixture->stored('b', ['payload']));
    }

    // Releasing a deeply nested plan can exhaust the native stack and terminate PHP.
    #[Group('slow')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([false, false], 'clear')]
    #[TestWith([true, false], 'flush')]
    #[TestWith([true, true], 'one ordered update')]
    public function test_a_long_run_of_appends_can_be_released_safely(bool $flush, bool $ordered): void
    {
        $fixture = $this->fixture(batched: true);
        $fixture->seed(['id' => 'a', 'payload' => [-1]]);
        $row = $fixture->rows->withKey('a');
        if ($ordered) {
            $changes = new RowChanges();
            for ($i = 0; $i < 120_000; ++$i) {
                $changes = $changes->appendJsonValue('payload', $i);
            }
            $row->update($changes);
            unset($changes);
        } else {
            for ($i = 0; $i < 120_000; ++$i) {
                $row->update(['payload' => new AppendJsonValue($i)]);
            }
        }
        static::assertCount(1, $fixture->rows->updatePlan()->ordered);

        if ($flush) {
            $fixture->flush();
        } else {
            $fixture->rows->clear();
        }
        static::assertFalse($fixture->rows->hasPendingChanges());
        static::assertSame(['payload' => $flush ? range(-1, 119_999) : [-1]], $fixture->stored('a', ['payload']));
    }
}
