<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\MappedTable\Tests\Support\RowSetTestCase;
use Ultra\Schema\ColumnDefinition;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
#[CoversNamespace('Ultra\MappedTable')]
final class ScopeTest extends RowSetTestCase
{
    private const array A = ['tenant' => 'a'];
    private const array B = ['tenant' => 'b'];

    #[DataProvider('backends')]
    public function test_visibility_and_absence_are_scoped_before_and_after_flush(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')],
            protectAbsentKeys: true,
        );
        $rows = $fixture->newRows(scope: ['tenant']);
        foreach (['x', 'y'] as $id) {
            $rows->withKey($id, self::A)->upsert()->setColumn('status', 'open');
        }
        static::assertNull($rows->withKey('x', self::B)->observe());
        static::assertSame(['status' => 'open'], $rows->withKey('x', self::A)->get(['status']));
        $fixture->flush($rows);

        static::assertSame([null, null], $rows->observeMany(['x', 'y'], ['status'], self::B));
        static::assertSame(
            [['status' => 'open'], ['status' => 'open']],
            $rows->getMany(['x', 'y'], ['status'], self::A),
        );
        $fixture->flush($rows);
        $rows->withKey('x', self::A)->observe(['status']);
        $fixture->seed(['id' => 'x', 'tenant' => 'b', 'status' => 'open']);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush($rows);
    }

    #[DataProvider('backends')]
    public function test_a_batch_normalizes_its_shared_scope_once_and_keeps_composite_keys_distinct(string $backend): void
    {
        $fixture = $this->fixture(
            $backend,
            keyColumns: ['warehouse', 'id'],
            columnTypes: [
                'tenant' => new ColumnDefinition('tenant', type: 'uuid'),
            ],
        );
        $rows = $fixture->newRows(scope: ['tenant']);
        $tenant = new class implements \Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;
                return 'AAAAAAAA-0000-0000-0000-000000000001';
            }
        };
        $north = ['warehouse' => 'north', 'id' => 'x'];
        $south = ['warehouse' => 'south', 'id' => 'x'];
        $fixture->seed($north + ['tenant' => 'aaaaaaaa-0000-0000-0000-000000000001', 'status' => 'open']);
        $fixture->seed($south + ['tenant' => 'bbbbbbbb-0000-0000-0000-000000000002', 'status' => 'hidden']);

        static::assertSame(
            [['status' => 'open'], null, ['status' => 'open']],
            $rows->getMany([$north, $south, $north], ['status'], ['tenant' => $tenant]),
        );
        static::assertSame(1, $tenant->calls);
    }

    public static function writes(): iterable
    {
        foreach (self::backends() as [$backend]) {
            foreach (['update', 'delete', 'insert', 'insertIfAbsent', 'upsert', 'batch', 'keyOnly'] as $mode) {
                yield "$backend $mode" => [$backend, $mode];
            }
        }
    }

    #[DataProvider('writes')]
    public function test_wrong_scope_skips_updates_and_deletes_and_rejects_creations_atomically(
        string $backend,
        string $mode,
    ): void {
        $fixture = $this->fixture(
            $backend,
            columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')],
            batched: true,
        );
        $fixture->seed(['id' => 'x', 'tenant' => 'a', 'status' => 'ok']);
        $rows = $fixture->newRows(scope: ['tenant']);
        $handle = $rows->withKey('x', self::B);
        if ('batch' === $mode) {
            $rows->withKey('w', self::B)->upsert(['status' => 'bad']);
        }
        match ($mode) {
            'delete' => $handle->delete(),
            'insert' => $handle->insert(),
            'insertIfAbsent' => $handle->insertIfAbsent(['status' => 'bad']),
            'update' => $handle->update(['status' => 'bad']),
            'keyOnly' => $handle->upsert(),
            default => $handle->upsert(['status' => 'bad']),
        };
        if (in_array($mode, ['update', 'delete'], true)) {
            $fixture->flush($rows);
            static::assertSame(['tenant' => 'a', 'status' => 'ok'], $fixture->stored('x', ['tenant', 'status']));
            return;
        }
        try {
            $fixture->flush($rows);
            static::fail('A conflicting write must fail.');
        } catch (ConcurrencyException) {
            static::assertSame(['tenant' => 'a', 'status' => 'ok'], $fixture->stored('x', ['tenant', 'status']));
            static::assertFalse($fixture->stored('w'));
        }
    }

    #[DataProvider('backends')]
    public function test_a_second_scope_cannot_publish_a_competing_write_in_the_buffer(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')]);
        $rows = $fixture->newRows(scope: ['tenant']);
        $a = $rows->withKey('x', self::A);
        $b = $rows->withKey('x', self::B);
        $a->insert()->setColumn('status', 'first');
        static::assertNull($b->observe());
        try {
            $b->upsert()->setColumn('status', 'second');
            static::fail('The second write must fail before flush.');
        } catch (ConcurrencyException) {
            static::assertSame(['status' => 'first'], $a->get(['status']));
            static::assertNull($b->get());
        }
        $a->delete();
        $b->insert()->setColumn('status', 'second');
        static::assertSame(['status' => 'second'], $b->get(['status']));
        $fixture->flush($rows);
        static::assertSame(['tenant' => 'b', 'status' => 'second'], $fixture->stored('x', ['tenant', 'status']));

        $rows->withKey('x', self::B)->delete();
        $this->expectException(ConcurrencyException::class);
        $rows->withKey('x', self::A)->upsert();
    }

    #[DataProvider('backends')]
    public function test_optional_mutations_skip_rows_of_another_scope(string $backend): void
    {
        $fixture = $this->fixture($backend, columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')]);
        $rows = $fixture->newRows(scope: ['tenant']);
        foreach (['x', 'y'] as $id) {
            $fixture->seed(['id' => $id, 'tenant' => 'a', 'status' => 'original']);
        }
        $rows->withKey('x', self::B)->updateIfPresent()->setColumn('status', 'changed');
        $rows->withKey('y', self::B)->deleteIfPresent();
        $fixture->flush($rows);
        static::assertSame(
            [['status' => 'original'], ['status' => 'original']],
            $rows->getMany(['x', 'y'], ['status'], self::A),
        );
    }

    public function test_scope_cannot_be_reassigned_by_a_column_write(): void
    {
        $fixture = $this->fixture(columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')]);
        $rows = $fixture->newRows(scope: ['tenant']);
        $this->expectException(\InvalidArgumentException::class);
        $rows->withKey('x', self::A)->setColumn('tenant', 'b');
    }

    public function test_scoped_tables_refuse_unqualified_cleanup(): void
    {
        $fixture = $this->fixture(columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')]);
        $rows = $fixture->newRows(scope: ['tenant']);
        $this->expectException(\LogicException::class);
        $rows->reconcileRows([]);
    }

    #[TestWith([['id']])]
    #[TestWith([['status']])]
    #[TestWith([['missing']])]
    #[TestWith([['tenant', 'tenant']])]
    public function test_scope_requires_distinct_non_nullable_columns_outside_the_primary_key(array $scope): void
    {
        $fixture = $this->fixture(columnTypes: ['tenant' => new ColumnDefinition('tenant', type: 'text')]);
        $this->expectException(\InvalidArgumentException::class);
        $fixture->newRows(scope: $scope);
    }

    #[TestWith([[]])]
    #[TestWith([['tenant' => 'a', 'unknown' => 'a']])]
    public function test_scope_is_mandatory_and_exact(array $scope): void
    {
        $rows = $this->fixture(columnTypes: ['tenant' => new ColumnDefinition(
            'tenant',
            type: 'text',
        )])->newRows(scope: ['tenant']);
        $this->expectException(\InvalidArgumentException::class);
        $rows->withKey('x', $scope);
    }
}
