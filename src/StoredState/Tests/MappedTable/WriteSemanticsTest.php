<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MappedTable\BatchedRowMapping;
use Ultra\MappedTable\MappedRow;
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
        $row = $rows
            ->withKey('new')
            ->insert()
            ->setColumns(['units' => 3, 'event_count' => PHP_INT_MAX, 'status' => 'active', 'payload' => ['a']]);
        $rows
            ->withKey('new')
            ->insertIfAbsent()
            ->setColumn('status', 'default')
            ->setColumns(['units' => 0, 'note' => 'default'])
            ->incrementColumn('event_count', 1)
            ->setColumn('note', 'conditional', when: RowCondition::equals('status', 'active'))
            ->appendJsonValue('payload', 'default');
        $row->updateIfPresent()->incrementColumn('units', 1);
        $expected = ['units' => 4, 'event_count' => PHP_INT_MAX, 'status' => 'active', 'payload' => ['a']];
        static::assertSame($expected, $row->get([...array_keys($expected), 'note']));
        $fixture->flush();
        static::assertSame($expected + ['note' => null], $fixture->stored('new', [...array_keys($expected), 'note']));
    }

    #[DataProvider('backends')]
    public function test_optional_edits_are_discarded_when_a_strict_insert_requires_absence(string $backend): void
    {
        $fixture = $this->stock($backend);
        $rows = $fixture->rows;
        $rows
            ->withKey('new')
            ->updateIfPresent()
            ->setColumn('status', 'existing')
            ->incrementColumn('units', 10)
            ->incrementJsonKey('payload', 'count', 1);
        $row = $rows->withKey('new')->insert()->incrementColumn('units', 2)->setColumn('event_count', 1);
        $columns = ['units', 'status', 'payload'];
        static::assertSame(['units' => 2], $row->get($columns));
        $fixture->flush();
        static::assertSame(['units' => 2, 'status' => null, 'payload' => null], $fixture->stored('new', $columns));
    }

    #[DataProvider('backends')]
    public function test_optional_edits_only_affect_the_existing_branch_of_an_upsert_or_reconciliation(string $backend): void
    {
        $columns = ['status', 'payload', 'note'];
        $existing = ['status' => 'edited', 'payload' => ['count' => 2], 'note' => 'saved'];
        foreach (['upsert', 'reconcile'] as $operation) {
            $fixture = $this->fixture($backend, batched: true);
            $rows = $fixture->rows;
            $rows
                ->withKey('old')
                ->insert()
                ->setColumns(['status' => 'old', 'payload' => ['count' => 1]]);
            $fixture->flush();

            $desired = [];
            foreach (['old', 'new'] as $id) {
                $row = $rows->withKey($id);
                $row->updateIfPresent()->setColumn('status', 'edited')->incrementJsonKey('payload', 'count', 1);
                if ('upsert' === $operation) {
                    $row->upsert()->setColumn('note', 'saved');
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
    public function test_skipped_insert_defaults_do_not_evaluate_against_required_writes(string $backend): void
    {
        $stock = $this->stock($backend);
        $stock->seed(['id' => 'item', 'units' => 1, 'event_count' => 0]);
        $stock
            ->rows
            ->withKey('item')
            ->setColumn('event_count', PHP_INT_MAX)
            ->insertIfAbsent()
            ->incrementColumn('event_count', 1);
        $stock->flush();
        static::assertSame(['event_count' => PHP_INT_MAX], $stock->stored('item', ['event_count']));

        $fixture = $this->fixture($backend, batched: true);
        $fixture
            ->rows
            ->withKey('item')
            ->deleteIfPresent()
            ->insert()
            ->setColumn('payload', ['key' => 'value'])
            ->insertIfAbsent()
            ->appendJsonValue('payload', 1)
            ->incrementJsonKey('payload', 'missing', 1);
        $fixture->flush();
        static::assertSame(['payload' => ['key' => 'value']], $fixture->stored('item', ['payload']));
    }

    #[DataProvider('writeModels')]
    public function test_upsert_preserves_replacement_and_discards_the_old_values(string $backend, bool $batched): void
    {
        $fixture = $this->fixture($backend, batched: $batched);
        foreach (['strict', 'optional'] as $id) {
            $fixture->seed(['id' => $id, 'status' => 'old', 'note' => 'discard']);
            $row = $fixture->rows->withKey($id);
            if ('strict' === $id) {
                $row->delete();
            } else {
                $row->deleteIfPresent();
            }
            $row->insert()->setColumn('status', 'new')->upsert();
            static::assertSame(['status' => 'new'], $row->get(['status', 'note']));
        }
        $fixture->flush();
        foreach (['strict', 'optional'] as $id) {
            static::assertSame(['status' => 'new', 'note' => null], $fixture->stored($id, ['status', 'note']));
        }
    }

    #[DataProvider('writeModels')]
    public function test_strict_deletion_then_upsert_requires_a_stored_row(string $backend, bool $batched): void
    {
        $fixture = $this->fixture($backend, batched: $batched);
        $fixture->rows->withKey('missing')->delete()->upsert()->setColumn('status', 'new');
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_do_not_replace_an_earlier_required_update(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'row', 'status' => 'old', 'note' => 'keep']);
        $row = $fixture->rows->withKey('row')->setColumn('status', 'changed');
        $row->insertIfAbsent()->setColumns(['status' => 'default', 'note' => 'default']);
        $expected = ['status' => 'changed', 'note' => 'keep'];
        static::assertSame($expected, $row->get(['status', 'note']));
        $fixture->flush();
        static::assertSame($expected, $fixture->stored('row', ['status', 'note']));
    }

    #[DataProvider('backends')]
    public function test_list_edits_before_insert_if_absent_update_the_stored_list(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', ['old']);
        $fixture->flush();

        $row = $fixture->rows->withKey('doc')->appendJsonValue('payload', 'added');
        $row->insertIfAbsent()->appendJsonValue('payload', 'default');
        static::assertSame(['payload' => ['old', 'added']], $row->get(['payload']));
        $fixture->flush();
        static::assertSame(['payload' => ['old', 'added']], $fixture->stored('doc', ['payload']));

        $fixture->rows->withKey('missing')->appendJsonValue('payload', 'added')->insertIfAbsent();
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_cannot_relax_a_required_update(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $row = $fixture->rows->withKey('missing')->setColumn('status', 'required');
        $row->insertIfAbsent()->setColumn('status', 'default');
        $row->updateIfPresent()->setColumn('note', 'later');
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('writeModels')]
    public function test_a_later_upsert_preserves_the_cancelled_strict_insertion_precondition(
        string $backend,
        bool $batched,
    ): void {
        $fixture = $this->fixture($backend, batched: $batched);
        $fixture->rows->withKey('late')->insert()->delete()->upsert()->setColumn('status', 'new');
        $fixture->seed(['id' => 'late', 'status' => 'concurrent']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    /** @return iterable<string, array{string, list<string>, bool, bool, bool}> */
    public static function deletions(): iterable
    {
        // Prefix, strict delete requires storage, optional delete requires storage.
        $cases = [
            [[], true, false],
            [['update'], true, true],
            [['updateIfPresent'], true, false],
            [['insert'], false, false],
            [['insertIfAbsent'], false, false],
            [['upsert'], false, false],
            [['reconcile'], false, false],
            [['delete', 'reconcile'], true, true],
            [['deleteIfPresent', 'reconcile'], false, false],
            [['updateIfPresent', 'insertIfAbsent'], false, false],
            [['update', 'insertIfAbsent'], true, true],
            [['upsert', 'insertIfAbsent'], false, false],
            [['insertIfAbsent', 'updateIfPresent'], false, false],
            [['insertIfAbsent', 'upsert'], false, false],
            [['delete', 'insertIfAbsent'], true, true],
            [['delete', 'upsert'], true, true],
            [['delete', 'insert'], true, true],
            [['deleteIfPresent', 'insert'], false, false],
            [['deleteIfPresent', 'insertIfAbsent'], false, false],
            [['deleteIfPresent', 'upsert'], false, false],
            [['deleteIfPresent', 'insert', 'upsert'], false, false],
            [['deleteIfPresent', 'insert', 'insertIfAbsent'], false, false],
            [['update', 'deleteIfPresent', 'insert'], true, true],
        ];
        foreach (self::backends() as $name => [$backend]) {
            foreach ($cases as [$prefix, $strict, $optional]) {
                foreach (['delete' => $strict, 'deleteIfPresent' => $optional] as $operation => $requiresRow) {
                    foreach ([false, true] as $stored) {
                        $label = implode(' ', [...$prefix, $operation, $stored ? 'present' : 'absent']);
                        yield "$name $label" => [$backend, $prefix, 'delete' === $operation, $stored, $requiresRow];
                    }
                }
            }
        }
    }

    /** @param list<string> $prefix */
    #[DataProvider('deletions')]
    public function test_batched_deletion_respects_the_initial_row_requirement(
        string $backend,
        array $prefix,
        bool $strict,
        bool $stored,
        bool $requiresRow,
    ): void {
        $fixture = $this->fixture($backend, batched: true);
        $row = $fixture->rows->withKey('item');
        foreach ($prefix as $operation) {
            match ($operation) {
                'update' => $row->setColumn('status', 'changed'),
                'updateIfPresent' => $row->updateIfPresent()->setColumn('note', 'changed'),
                'insert' => $row->insert()->setColumn('status', 'created'),
                'insertIfAbsent' => $row->insertIfAbsent()->setColumn('status', 'default'),
                'upsert' => $row->upsert()->setColumn('status', 'saved'),
                'reconcile' => $fixture->rows->reconcileRows([new MappedRow(['id' => 'item'], ['status' => 'saved'])]),
                'delete' => $row->delete(),
                'deleteIfPresent' => $row->deleteIfPresent(),
            };
        }
        $strict ? $row->delete() : $row->deleteIfPresent();
        static::assertNull($row->get());
        if ($stored) {
            $fixture->seed(['id' => 'item', 'status' => 'original']);
        } elseif ($requiresRow) {
            $this->expectException(ConcurrencyException::class);
        }
        $fixture->flush();
        // Cancelling a strict insertion leaves an independently created row alone.
        $expected = $stored && ['insert'] === $prefix ? ['status' => 'original'] : false;
        static::assertSame($expected, $fixture->stored('item', ['status']));
    }

    #[DataProvider('backends')]
    public function test_separate_handles_keep_optional_updates_out_of_insert_defaults(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'status' => 'old', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $fixture->rows->withKey($id)->updateIfPresent()->setColumn('status', 'changed');
            $fixture
                ->rows
                ->withKey($id)
                ->insertIfAbsent()
                ->setColumn('note', 'default')
                ->mergeJsonObject('payload', ['count' => 1])
                ->incrementJsonKey('payload', 'count', 1);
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
            ->upsert()
            ->setColumn('note', 'changed', when: RowCondition::equals('status', 'open'));
        $fixture->flush();
        static::assertSame(['note' => 'initial'], $fixture->stored('new', ['note']));
    }

    #[DataProvider('backends')]
    public function test_optional_edits_before_insert_if_absent_only_apply_on_conflict(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture
            ->rows
            ->withKey('existing')
            ->insert()
            ->setColumns(['status' => 'old', 'note' => 'keep', 'payload' => ['a']]);
        $fixture->flush();
        foreach (['new', 'existing'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->updateIfPresent()
                ->setColumn('status', 'changed')
                ->appendJsonValue('payload', 'b')
                ->insertIfAbsent()
                ->setColumn('note', 'default')
                ->appendJsonValue('payload', 'c');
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
    public function test_rejected_optional_edits_leave_insert_defaults_unchanged(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $row = $fixture->rows->withKey($id)->insertIfAbsent()->setColumn('status', 'initial');
            $before = $fixture->rows->updatePlan();
            $optional = $row->updateIfPresent();
            foreach ([
                fn() => $optional->appendJsonValue('status', 1),
                fn() => $optional->setColumns(['status' => 'partial', 'unknown' => 'invalid']),
                fn() => $optional->setColumn('note', 'invalid', when: RowCondition::atLeast('status', 1)),
            ] as $invalid) {
                try {
                    $invalid();
                    static::fail('Expected invalid optional edit to be rejected.');
                } catch (\InvalidArgumentException) {
                    static::assertEquals($before, $fixture->rows->updatePlan());
                }
            }
            $row->setColumn('note', 'default');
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
        $row = $fixture
            ->rows
            ->withKey('existing')
            ->upsert()
            ->setColumn('note', 'changed', when: RowCondition::equals('status', 'open'));
        try {
            $fixture->rows->updatePlan();
            static::fail('A conflicting row cannot supply the required insert value.');
        } catch (\LogicException $exception) {
            static::assertStringContainsString('note', $exception->getMessage());
        }
        $row->insertIfAbsent()->setColumn('note', 'initial');
        $fixture->flush();
        static::assertSame(['note' => 'changed'], $fixture->stored('existing', ['note']));
    }

    #[DataProvider('backends')]
    public function test_insert_defaults_preserve_preceding_updates_and_only_apply_on_creation(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'present', 'status' => 'old', 'note' => 'keep']);
        $fixture->seed(['id' => 'checked', 'status' => 'old', 'note' => 'keep']);
        foreach (['new', 'present'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->upsert()
                ->setColumn('status', 'changed')
                ->insertIfAbsent()
                ->setColumns(['note' => 'default', 'status' => 'created'])
                ->appendJsonValue('payload', 1)
                ->upsert()
                ->appendJsonValue('payload', 2);
        }
        $fixture
            ->rows
            ->withKey('checked')
            ->upsert()
            ->setColumn('status', 'changed', when: RowCondition::equals('status', 'old'))
            ->insertIfAbsent()
            ->setColumn('note', 'default');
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
    public function test_optional_edits_follow_insert_defaults_on_both_branches(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'existing', 'note' => 'keep']);
        foreach (['new', 'existing'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->insertIfAbsent()
                ->setColumn('note', 'default')
                ->updateIfPresent()
                ->setColumn('status', 'changed');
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
            ('strict' === $id ? $row->insert() : $row->upsert())->incrementColumn(
                'units',
                1,
                when: RowCondition::equals('status', 'open'),
            );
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
        $row = $fixture
            ->rows
            ->withKey('item')
            ->upsert()
            ->incrementColumn('units', 1, when: RowCondition::equals('status', 'open'));
        static::assertSame([], $row->get(['units']));
        $fixture->flush();
        static::assertSame(['units' => 12], $fixture->stored('item', ['units']));
    }

    #[DataProvider('backends')]
    public function test_a_long_chain_of_conditions_reuses_preceding_increment_results(string $backend): void
    {
        $fixture = $this->stock($backend);
        $row = $fixture->rows->withKey('item')->upsert()->incrementColumn('units', 1)->setColumn('event_count', 0);
        for ($i = 1; $i <= 32; ++$i) {
            $row->incrementColumn('units', 1, when: RowCondition::atLeast('units', $i));
        }
        static::assertSame(['units' => 33], $row->get(['units']));
        $fixture->seed(['id' => 'item', 'units' => 2, 'event_count' => 0]);
        $fixture->flush();
        static::assertSame(['units' => 35], $fixture->stored('item', ['units']));
    }

    #[DataProvider('backends')]
    public function test_an_upsert_after_insert_if_absent_preserves_existing_values_and_extends_defaults(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture
            ->rows
            ->withKey('existing')
            ->insert()
            ->setColumns(['status' => 'old', 'payload' => ['a']]);
        $fixture->flush();
        foreach (['existing', 'new'] as $id) {
            $fixture->rows->withKey($id)->insertIfAbsent()->setColumns(['status' => 'new', 'payload' => []]);
            $fixture
                ->rows
                ->withKey($id)
                ->upsert()
                ->addJsonValueIfAbsent('payload', 'b')
                ->setColumn('note', 'changed', when: RowCondition::equals('status', 'old'));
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
    public function test_list_edits_initialize_null_and_skip_missing_optional_rows(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->seed(['id' => 'empty', 'payload' => null]);
        $fixture->rows->withKey('empty')->appendJsonValue('payload', null)->addJsonValueIfAbsent('payload', null);
        $fixture->rows->withKey('missing')->updateIfPresent()->appendJsonValue('payload', 'ignored');
        $fixture->rows->withKey('removed')->insert()->appendJsonValue('payload', 1)->removeJsonValue('payload', 1);
        $fixture->flush();
        static::assertSame(['payload' => [null]], $fixture->stored('empty', ['payload']));
        static::assertSame(['payload' => []], $fixture->stored('removed', ['payload']));
        static::assertFalse($fixture->stored('missing'));
    }

    #[DataProvider('backends')]
    public function test_insert_if_absent_keeps_a_concurrent_insert_and_composes_initial_values(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        foreach (['new', 'taken'] as $id) {
            $fixture
                ->rows
                ->withKey($id)
                ->insertIfAbsent()
                ->appendJsonValue('payload', 'first')
                ->setColumn('status', 'ready', when: RowCondition::equals('payload', ['first']));
        }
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
            $fixture
                ->rows
                ->withKey($id)
                ->insert()
                ->setColumn('payload', [1, '1', 1, null, ['a' => 1, 'b' => 2]]);
        }
        $fixture->flush();
        foreach (['a', 'b'] as $id) {
            $row = $fixture
                ->rows
                ->withKey($id)
                ->removeJsonValue('payload', 1.0)
                ->addJsonValueIfAbsent('payload', ['b' => 2, 'a' => 1])
                ->addJsonValueIfAbsent('payload', ['a' => 1])
                ->appendJsonValue('payload', [$id])
                ->appendJsonValue('payload', [$id])
                ->removeJsonValue('payload', null);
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
            ('insert' === $id ? $row->insert() : $row->upsert())
                ->setColumn('note', 'known', when: RowCondition::equals('id', $id))
                ->incrementColumn('units', 2)
                ->incrementColumn('event_count', 1, when: RowCondition::atLeast('units', 2))
                ->setColumn('status', 'large', when: RowCondition::atLeast('units', 4))
                ->appendJsonValue('payload', 'added');
            static::assertSame(['event_count' => 1, 'payload' => ['added']], $row->get(['event_count', 'payload']));
        }
        $fixture->seed([
            'id' => 'existing',
            'units' => 3,
            'event_count' => 8,
            'payload' => 'memory' === $backend ? ['old'] : '["old"]',
        ]);
        $fixture->flush();
        static::assertSame(
            ['units' => 5, 'event_count' => 9, 'status' => 'large', 'payload' => ['old', 'added']],
            $fixture->stored('existing', ['units', 'event_count', 'status', 'payload']),
        );
        foreach (['insert', 'new'] as $id) {
            static::assertSame(
                ['units' => 2, 'event_count' => 1, 'payload' => ['added']],
                $fixture->stored($id, ['units', 'event_count', 'payload']),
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
            $rows->withKey($id)->insert()->setColumn('payload', $original);
        }
        $fixture->flush();

        $empty = new \stdClass();
        $expected = [];
        foreach (['a' => '0', 'b' => 'key.with "quotes"'] as $id => $key) {
            $delta = 'a' === $id ? -5 : 2;
            $row = $rows
                ->withKey($id)
                ->mergeJsonObject('payload', (object) [$key => 4, 'reason' => 'previous'])
                ->mergeJsonObject('payload', ['nested' => $empty, 'reason' => null])
                ->incrementJsonKey('payload', $key, $delta);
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
    public function test_invalid_json_counters_fail_in_the_view_and_at_flush_even_when_optional(
        string $backend,
        mixed $base,
        int $delta,
    ): void {
        $fixture = $this->fixture($backend, batched: true);
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', $base);
        $fixture->flush();
        $row = $fixture->rows->withKey('doc')->updateIfPresent()->incrementJsonKey('payload', 'n', $delta);

        try {
            $row->get(['payload']);
            static::fail('A buffered read must reject the invalid document.');
        } catch (\InvalidArgumentException|\OverflowException $exception) {
            $this->expectException('postgres' === $backend ? DriverException::class : $exception::class);
        }
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_json_object_writes_require_an_existing_row_unless_optional(string $backend): void
    {
        $fixture = $this->fixture($backend, batched: true);
        $missing = $fixture
            ->rows
            ->withKey('doc')
            ->updateIfPresent()
            ->mergeJsonObject('payload', ['n' => PHP_INT_MAX])
            ->incrementJsonKey('payload', 'n', 1);
        static::assertNull($missing->get(['payload']));
        $fixture->flush();
        static::assertFalse($fixture->stored('doc'));

        $fixture->rows->withKey('doc')->mergeJsonObject('payload', ['n' => 1]);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    public function test_json_writes_reject_invalid_operands_before_registering_work(): void
    {
        $rows = $this->fixture(batched: true)->rows;
        $row = $rows->withKey('doc');
        foreach ([
            fn() => $row->appendJsonValue('status', 1),
            fn() => $row->removeJsonValue('payload', "bad\0value"),
            fn() => $row->addJsonValueIfAbsent('payload', INF),
            fn() => $row->mergeJsonObject('payload', []),
            fn() => $row->mergeJsonObject('payload', [1, 2]),
            fn() => $row->incrementJsonKey('payload', "bad\0key", 1),
            fn() => $row->incrementJsonKey('status', 'count', 1),
            fn() => $row->mergeJsonObject('id', ['id' => 1]),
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
        $rows->withKey('assigned')->insert()->setColumn('payload', ['attempts' => 1, 'source' => 'import']);
        $rows->withKey('initialized')->insert();
        $rows->withKey('absent')->insert()->mergeJsonObject('payload', ['attempts' => 0]);
        $rows
            ->withKey('assigned')
            ->incrementJsonKey('payload', 'attempts', 2)
            ->mergeJsonObject('payload', ['ready' => true]);
        $rows
            ->withKey('initialized')
            ->mergeJsonObject('payload', ['attempts' => 4])
            ->incrementJsonKey('payload', 'attempts', 1);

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
        $fixture->rows->withKey('doc')->insert()->setColumn('payload', ['attempts' => 2, 'old' => true]);
        $fixture->flush();
        $new = $fixture->rows->withKey('doc')->delete()->insert();
        try {
            $new->incrementJsonKey('payload', 'attempts', 1);
            static::fail('A new document needs an initial counter.');
        } catch (\InvalidArgumentException) {
            static::assertSame([], $new->get(['payload']));
        }
        $new->mergeJsonObject('payload', ['attempts' => 0])->incrementJsonKey('payload', 'attempts', 1);
        $fixture->flush();
        static::assertSame(['payload' => ['attempts' => 1]], $fixture->stored('doc', ['payload']));
    }

    public function test_json_writes_requiring_a_stored_value_reject_plans_that_can_create_a_row(): void
    {
        $rows = $this->fixture(batched: true)->rows;
        foreach ([
            fn() => $rows->withKey('b')->upsert()->incrementJsonKey('payload', 'n', 1),
            fn() => $rows->withKey('c')->incrementJsonKey('payload', 'n', 1)->insert(),
            fn() => $rows->withKey('d')->mergeJsonObject('payload', ['n' => 1])->upsert(),
        ] as $invalidWrite) {
            try {
                $invalidWrite();
                static::fail('Expected an update-only expression to reject row creation.');
            } catch (\LogicException $exception) {
                static::assertStringContainsString('existing row', $exception->getMessage());
            }
        }
    }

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
                $rows->withKey(1)->incrementColumn($column, 1);
                static::fail('Expected increment to reject ' . $column);
            } catch (\InvalidArgumentException) {
                static::assertFalse($rows->hasPendingChanges());
            }
        }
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

    #[DataProvider('writeModels')]
    public function test_optional_writes_compose_with_local_insertions_and_deletions(
        string $backend,
        bool $batched,
    ): void {
        $fixture = $this->fixture($backend, batched: $batched);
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
