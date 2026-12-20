<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\RowCondition;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Postgres\UniqueConstraintViolation;
use Ultra\Schema\ColumnDefinition;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class OptimisticConcurrencyTest extends RowSetTestCase
{
    public function test_a_stale_check_only_read_prevents_even_the_first_insert_in_a_pipeline(): void
    {
        $fixture = $this->pipelineFixture(64);
        $db = $fixture->connection();
        $table = $fixture->tableName;
        $db->executeStatement("ALTER TABLE {$table} ADD COLUMN attempt bigint GENERATED ALWAYS AS IDENTITY");
        $fixture->rows->withKey('missing')->expectPresent();
        $fixture->rows->withKey('new')->insert();
        $db->beginTransaction();
        try {
            $fixture->unit()->flush();
            static::fail('The stale read must stop writes.');
        } catch (ConcurrencyException $error) {
            static::assertStringContainsString('Row expectation failed', $error->getMessage());
        } finally {
            $db->rollBack();
            $fixture->unit()->clear();
        }
        static::assertFalse($db->fetchOne("SELECT is_called FROM {$table}_attempt_seq"));
    }

    #[TestWith([1, 0, false], 'strict validation')]
    #[TestWith([2, 0, false], 'conflict ends the group')]
    #[TestWith([3, 0, true], 'later constraint violation in the same group')]
    #[TestWith([64, 64, true], 'conflict after a successful group')]
    #[TestWith([64, 62, false], 'conflict on the last command of a full group')]
    public function test_pipeline_reports_the_first_conflict_and_only_sends_the_remainder_of_its_group(
        int $size,
        int $prefix,
        bool $sentViolation,
    ): void {
        $fixture = $this->pipelineFixture($size);
        $db = $fixture->connection();
        $db->executeStatement('ALTER TABLE ' . $fixture->tableName . ' ADD UNIQUE (status)');
        $fixture->seed(['id' => 'b', 'status' => 'current']);
        $db->beginTransaction();
        $transaction = $db->fetchOne('SELECT txid_current()');
        $fixture->seed(['id' => 'before']);
        for ($i = 0; $i < $prefix; ++$i) {
            $fixture
                ->rows
                ->withKey(sprintf('0-%02d', $i))
                ->upsert()
                ->setColumn(0 === ($i % 2) ? 'note' : 'version_a', 'early');
        }
        $fixture->rows->withKey('a')->insert()->setColumn('status', 'first');
        $fixture->rows->withKey('b')->expectColumnValue('status', 'stale')->setColumn('status', 'changed');
        $fixture->rows->withKey('c')->insert()->setColumn('status', 'current');

        try {
            $db->transactional($fixture->unit()->flush(...));
            static::fail('A zero-row update must stop the flush.');
        } catch (ConcurrencyException $error) {
            static::assertStringContainsString('Conditional update failed', $error->getMessage());
            static::assertSame($transaction, $db->fetchOne('SELECT txid_current()'));
            static::assertSame(['status' => 'current'], $fixture->stored('b', ['status']));
            static::assertFalse($fixture->stored('c'));
            static::assertTrue($fixture->unit()->hasPendingChanges());
            if ($sentViolation) {
                static::assertInstanceOf(UniqueConstraintViolation::class, $error->getPrevious());
                static::assertSame('23505', $error->getPrevious()->sqlState);
                static::assertSame(['c', 'current'], $error->getPrevious()->params);
            } else {
                static::assertNull($error->getPrevious());
            }
            static::assertFalse($fixture->stored('a'));
            static::assertFalse($db->isRollbackOnly());
        }

        $fixture->unit()->clear();
        $fixture->rows->withKey('after')->insert();
        $fixture->unit()->flush();
        $db->commit();
        static::assertSame(
            ['after', 'b', 'before'],
            $db->fetchFirstColumn('SELECT id FROM ' . $fixture->tableName . ' ORDER BY id'),
        );
    }

    #[TestWith([1, 0, 0], 'one command at a time')]
    #[TestWith([3, 0, 1], 'one later insert executed in the conflicting group')]
    #[TestWith([64, 1_048_576, 0], 'byte limit ends the conflicting group')]
    public function test_a_conflict_leaves_group_writes_for_the_caller_to_roll_back_and_blocks_the_next_group(
        int $size,
        int $bytes,
        int $sequenceCalls,
    ): void {
        $fixture = $this->pipelineFixture($size);
        $db = $fixture->connection();
        $table = $fixture->tableName;
        // The sequence records insert attempts even after the caller rolls back.
        $db->executeStatement("ALTER TABLE {$table} ADD COLUMN attempt bigint GENERATED ALWAYS AS IDENTITY");
        $db->beginTransaction();
        $fixture->rows->withKey('a')->setColumn('status', 'first');
        $fixture->rows->withKey('b')->setColumn('note', 'second');
        $fixture->rows->withKey('c')->insert()->setColumn('note', str_repeat('x', $bytes));
        $fixture->rows->withKey('d')->upsert()->setColumn('status', 'next');

        try {
            $fixture->unit()->flush();
            static::fail('Both updates must miss their rows.');
        } catch (ConcurrencyException $error) {
            static::assertStringContainsString('{"id":"a"}', $error->getMessage());
            static::assertNull($error->getPrevious());
            static::assertSame(1 === $sequenceCalls ? ['c'] : [], $db->fetchFirstColumn("SELECT id FROM {$table}"));
        } finally {
            $db->rollBack();
            $fixture->unit()->clear();
        }
        static::assertSame(0, $db->fetchOne("SELECT count(*) FROM {$table}"));
        static::assertSame(
            $sequenceCalls,
            $db->fetchOne("SELECT CASE WHEN is_called THEN last_value ELSE 0 END FROM {$table}_attempt_seq"),
        );
    }

    #[DataProvider('backends')]
    public function test_json_updates_accumulate_across_units_and_preserve_unrelated_keys(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', ['n' => 10]);
        $fixture->flush();

        $first = $fixture->newRows();
        $first->withKey('doc')->mergeJsonObject('payload', ['first' => true])->incrementJsonKey('payload', 'n', 2);
        $second = $fixture
            ->rows
            ->withKey('doc')
            ->incrementJsonKey('payload', 'n', -3)
            ->mergeJsonObject('payload', ['second' => true]);
        static::assertEquals(['payload' => ['n' => 7, 'second' => true]], $second->get(['payload'])->await());

        $fixture->flush($first);
        $fixture->flush();
        static::assertEquals(
            ['payload' => ['n' => 9, 'first' => true, 'second' => true]],
            $fixture->stored('doc', ['payload']),
        );
    }

    #[DataProvider('backends')]
    public function test_observing_a_json_increment_protects_the_whole_object(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', ['n' => 10]);
        $fixture->flush();

        $row = $fixture->rows->withKey('doc')->incrementJsonKey('payload', 'n', 1);
        static::assertSame(['payload' => ['n' => 11]], $row->observe(['payload'])->await());
        $other = $fixture->newRows();
        $other->withKey('doc')->mergeJsonObject('payload', ['status' => 'ready']);
        $fixture->flush($other);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_observing_a_conditional_value_protects_the_columns_used_for_its_result(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'draft', 'note' => 'old']);
        $row = $fixture->rows->withKey('row')->setColumn('note', 'new', when: RowCondition::equals('status', 'draft'));
        static::assertSame([['note' => 'new']], $fixture->rows->observeMany(['row'], ['note'])->await());
        $row->setColumn('note', 'overwritten');
        $fixture->seed(['id' => 'row', 'status' => 'ready', 'note' => 'old']);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_expecting_a_conditional_value_checks_it_before_later_writes(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'draft', 'note' => 'old']);
        $fixture
            ->rows
            ->withKey('row')
            ->setColumn('note', 'new', when: RowCondition::equals('status', 'draft'))
            ->expectColumnValue('note', 'new')
            ->setColumn('note', 'overwritten');
        $fixture->seed(['id' => 'row', 'status' => 'ready', 'note' => 'old']);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_observing_an_increment_guards_the_stored_base_after_an_assignment(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 10, 'event_count' => 1]);
        $row = $fixture->rows->withKey('row')->upsert()->incrementColumn('units', 6);
        static::assertSame(['units' => 16], $row->observe(['units'])->await());
        $row->setColumn('units', 17);
        $fixture->seed(['id' => 'row', 'units' => 16, 'event_count' => 1]);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function observedCounterWrites(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield "$name insertion" => [$backend, false];
            yield "$name cancelled insertion" => [$backend, true];
        }
    }

    #[DataProvider('observedCounterWrites')]
    public function test_observing_a_new_counter_guards_the_absence_that_supplied_its_base(
        string $backend,
        bool $cancel,
    ): void {
        $fixture = $this->stock($backend, protectAbsentKeys: $cancel);
        $row = $fixture->rows->withKey('new')->upsert()->incrementColumn('units', 6)->incrementColumn('event_count', 1);
        static::assertSame([['units' => 6]], $fixture->rows->observeMany(['new'], ['units'])->await());
        if ($cancel) {
            $row->delete();
        }
        $fixture->seed(['id' => 'new', 'units' => 10, 'event_count' => 1]);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_expecting_an_incremented_value_checks_its_base(string $backend): void
    {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'row', 'units' => 10, 'event_count' => 1]);
        $fixture
            ->rows
            ->withKey('row')
            ->incrementColumn('units', -2)
            ->expectColumnValue('units', 8)
            ->incrementColumn('units', 1);
        $fixture->flush();
        static::assertSame(['units' => 9], $fixture->stored('row', ['units']));
    }

    #[DataProvider('backends')]
    public function test_grouped_observation_preserves_order_and_the_buffered_view(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, protectAbsentKeys: true);
        $a = ['tenant' => 'shop', 'owner' => 'a', 'id' => 'same'];
        $b = ['tenant' => 'shop', 'owner' => 'b', 'id' => 'same'];
        $created = ['tenant' => 'shop', 'owner' => 'a', 'id' => 'new'];
        $missing = ['tenant' => 'shop', 'owner' => 'a', 'id' => 'missing'];
        static::assertSame([], $rows->observeMany([])->await());
        static::assertFalse($rows->hasPendingChanges());
        $fixture->seed($a + ['status' => 'draft', 'note' => null]);
        $fixture->seed($b + ['status' => 'other', 'note' => 'removed']);
        $rows->withKey($a)->observe(['status'])->await();
        $rows->withKey($a)->setColumn('status', 'paid');
        $rows->withKey($b)->delete();
        $rows->withKey($created)->insert()->setColumn('status', 'local');

        static::assertSame(
            [
                null,
                ['status' => 'paid', 'note' => null],
                ['status' => 'local'],
                null,
                ['status' => 'paid', 'note' => null],
            ],
            $rows->observeMany([$b, $a, $created, $missing, new MappedKey($a)], ['status', 'note'])->await(),
        );

        static::assertSame(
            [
                new MappedKey($created)->values,
                new MappedKey($a)->values,
            ],
            $rows->observeMany([$created, $a], [])->await(),
        );
        $fixture->seed($a + ['status' => 'concurrent', 'note' => null]);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function concurrentGroupChanges(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield "$name stored null changes" => [$backend, false];
            yield "$name missing row appears" => [$backend, true];
        }
    }

    #[DataProvider('concurrentGroupChanges')]
    public function test_grouped_observation_guards_stored_null_and_absence(string $backend, bool $create): void
    {
        $fixture = $this->fixture($backend, protectAbsentKeys: true);
        $fixture->seed(['id' => 'present', 'note' => null]);
        static::assertSame(
            [null, ['note' => null]],
            $fixture->rows->observeMany(['missing', 'present'], ['note'])->await(),
        );
        $fixture->seed(['id' => $create ? 'missing' : 'present', 'note' => 'concurrent']);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_a_conflicting_group_observation_installs_none_of_its_new_expectations(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $rows = $fixture->rows;
        $fixture->seed(['id' => 'first', 'status' => 'old']);
        $fixture->seed(['id' => 'second', 'status' => 'old']);
        $rows->withKey('second')->observe(['status'])->await();
        $fixture->seed(['id' => 'second', 'status' => 'changed']);

        try {
            $rows->observeMany(['first', 'second'], ['status'])->await();
            static::fail('A conflicting observation must fail.');
        } catch (ConcurrencyException) {
            $fixture->seed(['id' => 'first', 'status' => 'new']);
            $fixture->seed(['id' => 'second', 'status' => 'old']);
            $fixture->flush();
            static::assertFalse($rows->hasPendingChanges());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function unsupportedAbsenceChecks(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach ([
                'expectAbsent',
                'observe',
                'delete',
                'cancel',
                'expect after cancel',
                'observe after cancel',
                'observe insert',
                'expect local column',
            ] as $operation) {
                yield $backend . ' ' . $operation => [$backend, $operation];
            }
        }
    }

    #[DataProvider('unsupportedAbsenceChecks')]
    public function test_default_mapping_rejects_final_absence_observations_before_writing(
        string $backend,
        string $operation,
    ): void {
        $fixture = $this->fixture($backend);
        $fixture->rows->withKey('first')->insert()->setColumn('status', 'new');
        $row = $fixture->rows->withKey('absent');
        match ($operation) {
            'expectAbsent' => $row->expectAbsent(),
            'observe' => $row->observe([])->await(),
            'delete' => $row->expectAbsent()->delete(),
            'cancel' => $row->expectAbsent()->insert()->setColumn('status', 'cancelled')->delete(),
            'expect after cancel' => $row->insert()->delete()->expectAbsent(),
            'observe after cancel' => $row->insert()->delete()->observe([])->await(),
            'observe insert' => $row->insert()->observe([])->await(),
            'expect local column' => $row->insert()->setColumn('status', 'local')->expectColumnValue('status', 'local'),
        };
        if ('observe insert' === $operation || 'expect local column' === $operation) {
            $row->delete();
        }

        static::assertCount(2, $fixture->rows->updatePlan()->rowUpdates);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Set protectAbsentKeys: true on its RowMapping.');
        $fixture->storage->beginTransaction();
        try {
            $fixture->unit()->flush();
        } catch (\LogicException $exception) {
            static::assertFalse($fixture->stored('first'));
            throw $exception;
        } finally {
            $fixture->storage->rollBack();
        }
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function observations(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach (['columns', 'present', 'absent'] as $expectation) {
                yield $backend . ' explicit ' . $expectation => [$backend, $expectation, false, false];
                yield $backend . ' read ' . $expectation => [$backend, $expectation, true, false];
            }
        }
        foreach (['columns', 'absent'] as $expectation) {
            yield 'Postgres single writer ' . $expectation => ['postgres', $expectation, false, true];
        }
    }

    #[DataProvider('observations')]
    public function test_observations_without_writes_are_pending_and_reject_storage_changes(
        string $backend,
        string $expectation,
        bool $observe,
        bool $singleWriter,
    ): void {
        $fixture = $this->fixture($backend, protectAbsentKeys: 'absent' === $expectation);
        $rows = $fixture->newRows(singleWriter: $singleWriter);
        if ('absent' !== $expectation) {
            $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => null]);
        }
        $register = static function () use ($rows, $expectation, $observe): void {
            $row = $rows->withKey('row');
            if (!$observe) {
                match ($expectation) {
                    'columns' => $row->expectColumnValues(['status' => 'pending', 'note' => null]),
                    'present' => $row->expectPresent(),
                    'absent' => $row->expectAbsent(),
                };

                return;
            }

            if ('columns' === $expectation) {
                static::assertSame(['status' => 'pending', 'note' => null], $row->observe(['status', 'note'])->await());
            } else {
                static::assertSame('present' === $expectation ? ['id' => 'row'] : null, $row->observe([])->await());
            }
        };
        $register();
        static::assertTrue($rows->hasPendingChanges());
        $fixture->flush($rows);
        static::assertFalse($rows->hasPendingChanges());
        $register();
        if ('absent' === $expectation) {
            static::assertFalse($fixture->stored('row'));
            $fixture->seed(['id' => 'row', 'status' => 'created']);
        } elseif ('present' === $expectation) {
            $fixture->seed(['id' => 'row', 'status' => 'value changes are allowed']);
            $fixture->flush($rows);
            static::assertSame(['status' => 'value changes are allowed'], $fixture->stored('row', ['status']));
            $register();
            $fixture->delete('row');
        } else {
            $fixture->seed(['id' => 'row', 'status' => 'concurrent']);
        }
        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    #[DataProvider('backends')]
    public function test_observe_without_a_projection_protects_all_the_read_column_values(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => 'original']);
        $row = $fixture->rows->withKey(['id' => 'row']);
        static::assertSame(['status' => 'pending'], $row->observe(['status'])->await());
        $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => 'allowed']);
        $fixture->flush();

        $row = $fixture->rows->withKey('row');
        static::assertSame($row->get()->await(), $row->observe()->await());
        $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => 'conflict']);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_observing_an_unknown_column_keeps_a_blind_upsert(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $key = new MappedKey(['tenant' => 'one', 'owner' => 'order', 'id' => 'new']);
        $row = $rows->withKey($key)->upsert()->setColumn('status', 'draft');

        static::assertSame(
            ['tenant' => 'one', 'owner' => 'order', 'id' => 'new', 'status' => 'draft'],
            $row->get()->await(),
        );
        static::assertSame([], $row->get(['note'])->await());
        static::assertSame([], $row->observe(['note'])->await());
        static::assertSame(['status' => 'draft'], $row->observe(['status', 'note'])->await());
        static::assertSame(
            [],
            $rows->rowsForOwner(['tenant' => 'one', 'owner' => 'order'], ['note'])->await()[0]->columns,
        );
        $plan = $rows->updatePlan()->rowUpdates[0];
        static::assertSame(RowUpdatePlan::MODE_UPSERT, $plan->mode);
        static::assertNull($plan->expectedPresence);
        static::assertSame([], $plan->expectedColumns);

        $fixture->flush($rows);

        static::assertSame(['status' => 'draft'], $fixture->stored($key, ['status']));
    }

    #[DataProvider('backends')]
    public function test_observe_compares_a_stored_null_and_returns_a_buffered_null(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $key = new MappedKey(['tenant' => 'one', 'owner' => 'order', 'id' => 'existing']);
        $fixture->seed([...$key->values, 'status' => 'pending', 'note' => null]);
        $row = $rows->withKey($key)->upsert()->setColumn('status', null);

        static::assertSame(['status' => null, 'note' => null], $row->get(['status', 'note'])->await());
        static::assertSame(['status' => null, 'note' => null], $row->observe(['status', 'note'])->await());
        static::assertSame(
            $row->get(['status', 'note'])->await(),
            $rows->rowsForOwner(['tenant' => 'one', 'owner' => 'order'], ['status', 'note'])->await()[0]->columns,
        );
        $plan = $rows->updatePlan()->rowUpdates[0];
        static::assertSame(RowUpdatePlan::MODE_UPDATE, $plan->mode);
        static::assertSame(['note' => null], $plan->expectedColumns);

        $fixture->seed([...$key->values, 'status' => 'pending', 'note' => 'concurrent']);

        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush($rows);
        } finally {
            static::assertSame(
                ['status' => 'pending', 'note' => 'concurrent'],
                $fixture->stored($key, ['status', 'note']),
            );
        }
    }

    #[DataProvider('backends')]
    public function test_observing_a_replacement_only_returns_its_known_values(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $key = new MappedKey(['tenant' => 'one', 'owner' => 'order', 'id' => 'existing']);
        $fixture->seed([...$key->values, 'status' => 'pending', 'note' => 'old']);
        $row = $rows->withKey($key)->delete()->insert()->setColumn('status', 'replacement');

        static::assertSame(['status' => 'replacement'], $row->get(['status', 'note'])->await());
        static::assertSame(['status' => 'replacement'], $row->observe(['status', 'note'])->await());
        static::assertSame(
            $row->get(['status', 'note'])->await(),
            $rows->rowsForOwner(['tenant' => 'one', 'owner' => 'order'], ['status', 'note'])->await()[0]->columns,
        );
        $plan = $rows->updatePlan()->rowUpdates[0];
        static::assertSame(RowUpdatePlan::MODE_REPLACE, $plan->mode);
        static::assertSame(RowUpdatePlan::EXPECTED_PRESENT, $plan->expectedPresence);
        static::assertSame([], $plan->expectedColumns);
        $fixture->flush($rows);

        static::assertSame(['status' => 'replacement', 'note' => null], $fixture->stored($key, ['status', 'note']));
    }

    public function test_failed_multi_column_observation_leaves_previous_expectations_intact(): void
    {
        $fixture = $this->fixture();
        $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => 'new']);
        $row = $fixture->rows->withKey('row')->expectColumnValue('note', 'original');

        try {
            $row->observe(['status', 'note'])->await();
            static::fail('The previous expectation must be preserved.');
        } catch (ConcurrencyException) {
            static::assertSame(['note' => 'original'], $fixture->rows->updatePlan()->rowUpdates[0]->expectedColumns);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function conditionalWrites(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach (['update', 'delete'] as $operation) {
                yield $backend . ' ' . $operation => [$backend, $operation];
            }
        }
    }

    #[DataProvider('conditionalWrites')]
    public function test_conditional_writes_keep_the_original_expectation_and_merge_only_written_values(
        string $backend,
        string $operation,
    ): void {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'first', 'status' => 'draft', 'note' => null]);
        $fixture->seed(['id' => 'row', 'status' => 'pending', 'note' => null]);
        $rows = $fixture->rows;
        $rows->withKey('row')->expectColumnValue('status', 'pending')->setColumn('status', 'paid');
        $row = $rows->withKey('row');
        static::assertSame(['status' => 'paid', 'note' => null], $row->observe(['status', 'note'])->await());
        static::assertSame(
            ['status' => 'pending', 'note' => null],
            $rows->updatePlan()->rowUpdates[0]->expectedColumns,
        );
        $row->setColumn('status', 'shipped')->upsert();
        $rows
            ->withKey('first')
            ->expectColumnValues(['status' => 'draft', 'note' => null])
            ->setColumn('status', 'ready');
        $fixture->flush();
        static::assertSame(['status' => 'ready', 'note' => null], $fixture->stored('first', ['status', 'note']));
        static::assertSame(['status' => 'shipped', 'note' => null], $fixture->stored('row', ['status', 'note']));
        $rows->clear();

        $first = $rows->withKey('first')->expectColumnValue('note', null)->setColumn('status', 'delivered');
        $rows->withKey('row')->upsert()->setColumn('status', 'delivered');
        $rows->withKey('row')->expectColumnValue('note', null);
        if ('delete' === $operation) {
            $first->delete();
            $rows->withKey('row')->delete();
        }
        $fixture->seed(['id' => 'row', 'status' => 'shipped', 'note' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'ready', 'note' => null], $fixture->stored('first', ['status', 'note']));
            static::assertSame(
                ['status' => 'shipped', 'note' => 'concurrent'],
                $fixture->stored('row', ['status', 'note']),
            );
        }
    }

    public function test_postgres_optional_increments_merge_across_integer_aliases(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: [
            'id' => 'integer',
            'units' => new ColumnDefinition('units', type: 'integer'),
        ]);
        $fixture->seed(['id' => 1, 'units' => 10]);
        $rows = $fixture->rows;
        $rows->withKey('01')->updateIfPresent()->incrementColumn('units', 2);
        $rows->withKey(1)->updateIfPresent()->incrementColumn('units', 3);

        $updates = $rows->updatePlan()->rowUpdates;
        static::assertCount(1, $updates);
        static::assertSame(['units' => 5], $updates[0]->increments);
        $fixture->flush($rows);

        static::assertSame(['units' => 15], $fixture->stored(1, ['units']));
    }

    public function test_postgres_conditional_updates_apply_in_order_for_distinct_spellings_of_one_key(): void
    {
        $fixture = $this->fixture('postgres', columnTypes: [
            'id' => 'integer',
            'units' => new ColumnDefinition('units', type: 'integer'),
        ]);
        $fixture->seed(['id' => 1, 'units' => 10, 'status' => 'pending']);
        $rows = $fixture->rows;
        $rows
            ->withKey('01')
            ->incrementColumn('units', 2)
            ->setColumn('status', 'active', when: RowCondition::equals('status', 'pending'));
        $rows
            ->withKey(1)
            ->incrementColumn('units', 3)
            ->setColumn('status', 'archived', when: RowCondition::equals('status', 'active'));

        static::assertCount(1, $rows->updatePlan()->rowUpdates);
        $fixture->flush($rows);

        static::assertSame(['units' => 15, 'status' => 'archived'], $fixture->stored(1, ['units', 'status']));
    }

    #[DataProvider('conditionalWrites')]
    public function test_optional_writes_still_require_expected_presence(string $backend, string $operation): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'pending']);
        $row = $fixture->rows->withKey('row');
        if ('delete' === $operation) {
            $row->expectPresent()->deleteIfPresent();
        } else {
            $row->updateIfPresent()->setColumn('status', 'archived');
            static::assertSame(['status' => 'archived'], $row->observe(['status'])->await());
        }
        $fixture->delete('row');

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('conditionalWrites')]
    public function test_optional_writes_still_require_observed_absence(string $backend, string $operation): void
    {
        $fixture = $this->fixture($backend, protectAbsentKeys: true);
        $row = $fixture->rows->withKey('row');
        if ('delete' === $operation) {
            static::assertNull($row->observe([])->await());
            $row->deleteIfPresent();
        } else {
            $row->updateIfPresent()->setColumn('status', 'archived');
            static::assertNull($row->observe([])->await());
        }
        $fixture->seed(['id' => 'row', 'status' => 'concurrent']);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('conditionalWrites')]
    public function test_optional_writes_still_require_expected_column_values(string $backend, string $operation): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'row', 'status' => 'pending']);
        $row = $fixture->rows->withKey('row')->expectColumnValue('status', 'pending');
        if ('delete' === $operation) {
            $row->deleteIfPresent();
        } else {
            $row->updateIfPresent()->setColumn('status', 'archived');
        }
        $fixture->seed(['id' => 'row', 'status' => 'concurrent']);

        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame(['status' => 'concurrent'], $fixture->stored('row', ['status']));
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function mixedUpdateOrders(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield $name . ' optional first' => [$backend, true];
            yield $name . ' strict first' => [$backend, false];
        }
    }

    #[DataProvider('mixedUpdateOrders')]
    public function test_a_strict_update_requires_presence_for_all_changes_to_the_same_key(
        string $backend,
        bool $optionalFirst,
    ): void {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        if ($optionalFirst) {
            $rows->withKey('row')->updateIfPresent()->setColumn('units', 3);
            $rows->withKey('row')->incrementColumn('units', 2);
        } else {
            $rows->withKey('row')->setColumns(['units' => 3]);
            $rows->withKey('row')->updateIfPresent()->incrementColumn('units', 2);
        }

        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function optionalAndRequiredWrites(): iterable
    {
        foreach (self::conditionalWrites() as $name => [$backend, $operation]) {
            yield $name => [$backend, $operation, false];
        }
        yield 'single-writer update' => ['postgres', 'update', true];
        yield 'single-writer delete' => ['postgres', 'delete', true];
    }

    #[DataProvider('optionalAndRequiredWrites')]
    public function test_optional_writes_do_not_relax_other_rows_in_the_same_flush(
        string $backend,
        string $operation,
        bool $singleWriter,
    ): void {
        $fixture = $this->stock($backend);
        $fixture->seed(['id' => 'a-optional', 'units' => 3, 'event_count' => 1]);
        $rows = $fixture->newRows(singleWriter: $singleWriter);
        $optional = $rows->withKey('a-optional');
        $required = $rows->withKey('b-required');
        if ('delete' === $operation) {
            $optional->deleteIfPresent();
            $required->delete();
        } else {
            $optional->updateIfPresent()->incrementColumn('units', 1);
            $required->incrementColumn('units', 1);
        }

        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush($rows);
        } finally {
            static::assertSame(['units' => 3], $fixture->stored('a-optional', ['units']));
        }
    }

    public function test_expectations_on_created_or_deleted_rows_use_the_local_view(): void
    {
        $fixture = $this->fixture();
        $fixture->seed(['id' => 'deleted', 'status' => 'pending']);
        $rows = $fixture->rows;
        $rows->withKey('created')->expectAbsent()->setColumn('status', 'new');
        $created = $rows->withKey('created');
        static::assertSame(['status' => 'new'], $created->observe(['status', 'note'])->await());
        $created->setColumn('note', 'draft');
        $rows->withKey('deleted')->expectColumnValue('status', 'pending')->delete();
        static::assertNull($rows->withKey('deleted')->observe([])->await());
        $fixture->flush();
        static::assertSame(['status' => 'new', 'note' => 'draft'], $fixture->stored('created', ['status', 'note']));
        static::assertFalse($fixture->stored('deleted'));
    }

    /** @return iterable<string, array{\Closure(MappedRowSet): mixed}> */
    public static function localConflicts(): iterable
    {
        yield 'stale buffered value' => [
            static fn(MappedRowSet $rows) => $rows
                ->withKey('row')
                ->expectColumnValue('status', 'old')
                ->setColumn('status', 'new')
                ->expectColumnValue('status', 'old'),
        ];
        yield 'contradictory committed values' => [
            static fn(MappedRowSet $rows) => $rows
                ->withKey('row')
                ->expectColumnValue('status', 'old')
                ->expectColumnValue('status', 'other'),
        ];
        yield 'presence after deletion' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->delete()->expectPresent(),
        ];
        yield 'column after deletion' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->delete()->expectColumnValue('status', 'old'),
        ];
        yield 'write after deletion' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->delete()->setColumn('status', 'new'),
        ];
        yield 'absence after write' => [
            static fn(MappedRowSet $rows) => $rows
                ->withKey('row')
                ->upsert()
                ->setColumn('status', 'new')
                ->expectAbsent(),
        ];
        yield 'presence after absence' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->expectAbsent()->expectPresent(),
        ];
        yield 'absence after presence' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->expectPresent()->expectAbsent(),
        ];
        yield 'column after absence' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->expectAbsent()->expectColumnValue('status', 'old'),
        ];
        yield 'insert after presence' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->expectPresent()->insert(),
        ];
        yield 'unwritten column on inserted row' => [
            static fn(MappedRowSet $rows) => $rows->withKey('row')->insert()->expectColumnValue('status', 'old'),
        ];
    }

    #[DataProvider('localConflicts')]
    public function test_conflicting_local_expectations_fail_before_storage_is_touched(\Closure $prepare): void
    {
        $fixture = $this->fixture();
        $this->expectException(ConcurrencyException::class);
        try {
            $prepare($fixture->rows);
        } finally {
            static::assertFalse($fixture->stored('row'));
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function membershipChanges(): iterable
    {
        foreach (['memory', 'postgres'] as $backend) {
            foreach (['insertion', 'deletion'] as $change) {
                yield $backend . ' ' . $change => [$backend, $change, false];
            }
        }
        yield 'Postgres single writer insertion' => ['postgres', 'insertion', true];
    }

    #[DataProvider('membershipChanges')]
    public function test_membership_expectations_detect_both_insertions_and_deletions(
        string $backend,
        string $change,
        bool $singleWriter,
    ): void {
        $fixture = $this->fixture($backend);
        $rows = $fixture->newRows(singleWriter: $singleWriter);
        $fixture->seed(['id' => 'first']);
        $fixture->seed(['id' => 'second']);
        $rows->expectSameRowKeys(['second', 'first']);
        static::assertTrue($rows->hasPendingChanges());
        $fixture->flush($rows);
        static::assertFalse($rows->hasPendingChanges());
        $rows->expectSameRowKeys(['second', 'first']);
        if ('insertion' === $change) {
            $fixture->seed(['id' => 'late']);
        } else {
            $fixture->delete('second');
        }
        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    #[DataProvider('backends')]
    public function test_membership_expectations_allow_local_writes_but_keep_other_rows_guarded(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $fixture->seed(['id' => 'existing', 'status' => 'old']);
        $rows = $fixture->rows;
        $rows->expectSameRowKeys(['existing']);
        $rows->withKey('existing')->expectColumnValue('status', 'old')->setColumn('status', 'updated');
        $rows->withKey('added')->expectAbsent()->setColumn('status', 'new');
        $rows->expectSameRowKeys(['existing', 'added']);
        $fixture->flush();
        static::assertSame(['status' => 'updated'], $fixture->stored('existing', ['status']));
        static::assertSame(['status' => 'new'], $fixture->stored('added', ['status']));
        $rows->clear();

        $rows->withKey('another')->upsert()->setColumn('status', 'new');
        $rows->expectSameRowKeys(['existing', 'added', 'another']);
        // Re-observation must retain the committed expectation even when earlier writes decided some keys.
        $rows->expectSameRowKeys(['existing', 'added', 'another']);
        $fixture->seed(['id' => 'late']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    public function test_duplicate_expected_keys_are_rejected(): void
    {
        $rows = $this->fixture()->rows;
        $this->expectException(\InvalidArgumentException::class);
        $rows->expectSameRowKeys(['row', 'row']);
    }

    #[DataProvider('flushBackends')]
    public function test_membership_observation_keeps_the_absence_check_of_a_cancelled_insert(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend, protectAbsentKeys: true);
        $owner = ['tenant' => 'tenant', 'owner' => 'order'];
        $key = new MappedKey([...$owner, 'id' => 'line']);
        $row = $rows->withKey($key)->insert();
        static::assertEquals([$key], $rows->observeKeysForOwner($owner)->await());
        $row->delete();
        $fixture->seed($key->values);

        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    public function test_a_second_membership_expectation_cannot_discard_the_first(): void
    {
        $rows = $this->fixture()->rows;
        $rows->expectSameRowKeys(['first', 'second']);
        $rows->withKey('local')->upsert()->setColumn('status', 'new');
        $this->expectException(ConcurrencyException::class);
        $rows->expectSameRowKeys(['second', 'local']);
    }

    #[DataProvider('backends')]
    public function test_owner_expectations_ignore_local_writes_only_in_their_collection(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $empty = ['tenant' => 'a', 'owner' => 'order'];
        $observed = ['tenant' => 'b', 'owner' => 'order'];
        $line = new MappedKey([...$observed, 'id' => 'line']);
        $local = new MappedKey([...$observed, 'id' => 'local']);
        $outside = new MappedKey(['tenant' => 'c', 'owner' => 'order', 'id' => 'line']);
        foreach ([$line, $local, $outside] as $key) {
            $fixture->seed([...$key->values, 'status' => 'original']);
        }

        $rows->withKey($local)->setColumn('status', 'local');
        $rows->expectSameRowKeysForOwner($observed, [$line, $local]);
        $rows->expectSameRowKeysForOwner($empty, []);
        $fixture->flush($rows);
        static::assertSame(['status' => 'local'], $fixture->stored($local, ['status']));
        static::assertSame(['status' => 'original'], $fixture->stored($outside, ['status']));

        $rows->withKey($local)->setColumn('status', 'rejected');
        $rows->expectSameRowKeysForOwner($observed, [$line, $local]);
        $rows->expectSameRowKeysForOwner($empty, []);
        $fixture->delete($line);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush($rows);
        } finally {
            static::assertSame(['status' => 'local'], $fixture->stored($local, ['status']));
        }
    }

    #[DataProvider('backends')]
    public function test_owner_membership_observations_precede_mutations_and_survive_local_reconciliation(string $backend): void
    {
        [$fixture, $rows] = $this->ownedRows($backend);
        $one = new MappedKey(['tenant' => 'one', 'owner' => 'order']);
        $two = new MappedKey(['tenant' => 'two', 'owner' => 'order']);
        $oneLine = $one->mergedWith(new MappedKey(['id' => 'line']));
        $twoLine = $two->mergedWith(new MappedKey(['id' => 'line']));
        $fixture->seed([...$twoLine->values, 'status' => 'old']);

        static::assertSame([], $rows->observeKeysForOwner($one->values)->await());
        static::assertEquals([$twoLine], $rows->observeKeysForOwner($two)->await());
        $rows->reconcileForOwner($one->values, []);
        $rows->withKey($twoLine)->setColumn('status', 'local');
        $rows->expectSameRowKeysForOwner($two->values, [$twoLine->values]);
        $fixture->seed([...$oneLine->values, 'status' => 'concurrent']);

        try {
            $fixture->flush($rows);
            static::fail('Reconciliation must retain the observation of the initially empty collection.');
        } catch (ConcurrencyException) {
            static::assertSame(['status' => 'concurrent'], $fixture->stored($oneLine, ['status']));
            static::assertSame(['status' => 'old'], $fixture->stored($twoLine, ['status']));
            static::assertTrue($rows->hasPendingChanges());
        }

        $rows->clear();
        static::assertEquals([$oneLine], $rows->observeKeysForOwner($one->values)->await());
        $fixture->seed([...$oneLine->values, 'status' => 'value change only']);
        $fixture->flush($rows);
        static::assertFalse($rows->hasPendingChanges());
        static::assertSame(['status' => 'value change only'], $fixture->stored($oneLine, ['status']));
    }
}
