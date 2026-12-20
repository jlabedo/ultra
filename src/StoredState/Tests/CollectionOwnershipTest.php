<?php

declare(strict_types=1);

namespace Ultra\StateStore\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\StateStore\Tests\Support\StateStoreTestCase;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
final class CollectionOwnershipTest extends StateStoreTestCase
{
    #[DataProvider('backends')]
    public function test_grouped_reads_keep_composite_owners_distinct_and_protect_empty_membership(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [CompositeOrderState::class]);
        $store = $fixture->store;
        $first = new CompositeOrderState(new CompositeOrderId('a', '1'), [
            new CompositeLineState(new CompositeLineId('s', 'blue'), 3),
        ]);
        $second = new CompositeOrderState(new CompositeOrderId('b', '1'), []);
        $other = new CompositeOrderState(new CompositeOrderId('a', '2'), [
            new CompositeLineState(new CompositeLineId('s', 'blue'), 5),
        ]);
        foreach ([$first, $second, $other] as $order) {
            $store->save($order);
        }
        static::assertEquals(
            [$other, $second, $first],
            $store
                ->loadMany(CompositeOrderState::class, [
                    $other->orderId,
                    $second->orderId,
                    $first->orderId,
                ])
                ->await(),
        );
        $fixture->flush();
        $missing = new CompositeOrderId('b', '2');
        $ids = [$second->orderId, $missing, $first->orderId, $second->orderId];
        static::assertEquals(
            [$second, null, $first, $second],
            $store->loadMany(CompositeOrderState::class, $ids)->await(),
        );
        static::assertFalse($fixture->unitOfWork->hasPendingChanges());

        $observed = $store->observeMany(CompositeOrderState::class, [$second->orderId, $first->orderId]);
        $read = $store->load(CompositeOrderState::class, $other->orderId);
        static::assertEquals($other, $read->await());
        static::assertEquals([$second, $first], $observed->await());
        static::assertTrue($fixture->unitOfWork->hasPendingChanges());

        [$competitor, $unit] = $fixture->newStore([CompositeOrderState::class]);
        $competitor->save(new CompositeOrderState($second->orderId, $first->lines));
        $fixture->flush($unit);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_successful_flush_consumes_owned_changes_and_allows_a_new_decision(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [OrderWithLinesState::class]);
        $store = $fixture->store;
        $registry = $fixture->unitOfWork;
        $initial = new OrderWithLinesState('one', 'pending', [new OrderLineState('first', 'SKU', 1)]);
        $store->observe(OrderWithLinesState::class, 'one')->await();
        $store->save($initial);
        $fixture->flush();
        static::assertFalse($registry->hasPendingChanges());
        static::assertEquals($initial, $store->observe(OrderWithLinesState::class, 'one')->await());

        $changed = new OrderWithLinesState('one', 'paid', [new OrderLineState('second', 'NEW', 2)]);
        $store->save($changed);
        $fixture->flush();
        $fixture->flush();
        static::assertFalse($registry->hasPendingChanges());
        static::assertEquals($changed, $store->load(OrderWithLinesState::class, 'one')->await());

        $store->delete(OrderWithLinesState::class, 'one');
        $fixture->flush();
        $fixture->flush();
        static::assertFalse($registry->hasPendingChanges());
        static::assertNull($store->observe(OrderWithLinesState::class, 'one')->await());
        // A completed deletion must not reject a new save or retain collection deletion ordering.
        $store->save($initial);
        $fixture->flush();
        static::assertFalse($registry->hasPendingChanges());
        static::assertEquals($initial, $store->load(OrderWithLinesState::class, 'one')->await());
    }

    public function test_collection_combines_composite_owner_and_item_keys(): void
    {
        [$database, , $store, $registry] = $this->newStore([CompositeOrderState::class]);

        $id = new CompositeOrderId('tenant-1', 'order-42');
        $store->save(new CompositeOrderState($id, [
            new CompositeLineState(new CompositeLineId('sku-1', 'blue'), 2),
        ]));
        $this->flush($database, $registry);

        $lineKey = new \Ultra\MappedTable\MappedKey([
            'tenant_id' => 'tenant-1',
            'order_number' => 'order-42',
            'line_sku' => 'sku-1',
            'line_variant' => 'blue',
        ]);
        static::assertSame(['quantity' => 2], $database->rowByKey('composite_order_lines', $lineKey, ['quantity']));

        $loaded = $store->load(CompositeOrderState::class, new CompositeOrderId('tenant-1', 'order-42'))->await();
        static::assertInstanceOf(CompositeOrderState::class, $loaded);
        static::assertCount(1, $loaded->lines);
        static::assertSame('blue', $loaded->lines[0]->lineId->variant);
    }

    public function test_load_hydrates_state_collection_from_scoped_row_set(): void
    {
        [$database, , $store] = $this->newStore([OrderWithLinesState::class]);
        $database->seedRow('orders', 'order_id', [
            'order_id' => 'order-123',
            'status' => 'pending',
        ]);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'order-123',
            'line_id' => 'line-2',
            'sku' => 'SKU-2',
            'quantity' => 1,
        ]);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'order-123',
            'line_id' => 'line-1',
            'sku' => 'SKU-1',
            'quantity' => 2,
        ]);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'other-order',
            'line_id' => 'line-3',
            'sku' => 'SKU-3',
            'quantity' => 9,
        ]);

        $state = $store->load(OrderWithLinesState::class, 'order-123')->await();

        static::assertInstanceOf(OrderWithLinesState::class, $state);
        static::assertSame('pending', $state->status);
        static::assertContainsOnlyInstancesOf(OrderLineState::class, $state->lines);
        static::assertSame(
            ['line-1', 'line-2'],
            array_map(static fn(OrderLineState $line): string => $line->lineId, $state->lines),
        );
    }

    public function test_save_persists_collection_rows_and_deletes_removed_rows(): void
    {
        [$database, , $store, $registry] = $this->newStore([OrderWithLinesState::class]);
        $database->seedRow('orders', 'order_id', [
            'order_id' => 'order-123',
            'status' => 'pending',
        ]);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'order-123',
            'line_id' => 'line-1',
            'sku' => 'OLD',
            'quantity' => 1,
        ]);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'order-123',
            'line_id' => 'line-2',
            'sku' => 'REMOVED',
            'quantity' => 1,
        ]);

        $store->save(new OrderWithLinesState('order-123', 'paid', [
            new OrderLineState('line-1', 'SKU-1', 3),
            new OrderLineState('line-3', 'SKU-3', 1),
        ]));

        $this->flush($database, $registry);

        static::assertSame(
            [
                'order_id' => 'order-123',
                'sku' => 'SKU-1',
                'quantity' => 3,
            ],
            $database->row(
                'order_lines',
                'line_id',
                'line-1',
                ['order_id', 'sku', 'quantity'],
                ['order_id' => 'order-123'],
            ),
        );
        static::assertFalse($database->row('order_lines', 'line_id', 'line-2'));
        static::assertSame(
            [
                'order_id' => 'order-123',
                'sku' => 'SKU-3',
                'quantity' => 1,
            ],
            $database->row(
                'order_lines',
                'line_id',
                'line-3',
                ['order_id', 'sku', 'quantity'],
                ['order_id' => 'order-123'],
            ),
        );
    }

    public static function membershipDecisions(): iterable
    {
        yield 'blind save imposes membership' => ['load', 'insert', true, false];
        yield 'observe protects an empty collection' => ['observe', 'insert', true, true];
        yield 'explicit expectation protects additions' => ['expect', 'insert', true, true];
        yield 'explicit expectation protects deletions' => ['expect', 'delete', true, true];
        yield 'read-only observation protects membership' => ['observe', 'insert', false, true];
    }

    #[DataProvider('membershipDecisions')]
    public function test_collection_decisions_preserve_owner_membership(
        string $read,
        string $change,
        bool $save,
        bool $conflict,
    ): void {
        [$database, , $store, $registry] = $this->newStore([OrderWithLinesState::class]);
        $database->seedRow('orders', 'order_id', ['order_id' => 'order-123', 'status' => 'pending']);
        if ('delete' === $change) {
            $database->seedRow('order_lines', 'line_id', [
                'order_id' => 'order-123',
                'line_id' => 'old',
                'sku' => 'SKU',
                'quantity' => 1,
            ]);
        }
        $state = 'observe' === $read
            ? $store->observe(OrderWithLinesState::class, 'order-123')->await()
            : $store->load(OrderWithLinesState::class, 'order-123')->await();
        static::assertInstanceOf(OrderWithLinesState::class, $state);
        if ('expect' === $read) {
            $store->expect($state);
        }
        if ($save) {
            $store->save($state);
        }
        if ('insert' === $change) {
            $database->seedRow('order_lines', 'line_id', [
                'order_id' => 'order-123',
                'line_id' => 'late',
                'sku' => 'SKU',
                'quantity' => 1,
            ]);
        } else {
            $database->deleteRowByKey('order_lines', new \Ultra\MappedTable\MappedKey([
                'order_id' => 'order-123',
                'line_id' => 'old',
            ]));
        }
        if ($conflict) {
            $this->expectException(ConcurrencyException::class);
        }
        $this->flush($database, $registry);
        $registry->clear();
        static::assertSame([], $store->load(OrderWithLinesState::class, 'order-123')->await()->lines);
    }

    public static function itemValueDecisions(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            yield $name . ' observe then save' => [$backend, 'observe', true, true];
            yield $name . ' explicit expectation then save' => [$backend, 'expect', true, true];
            yield $name . ' read-only batch' => [$backend, 'observeMany', false, true];
            yield $name . ' excluded column after observation' => [$backend, 'observe', false, false];
            yield $name . ' excluded column after explicit expectation' => [$backend, 'expect', false, false];
        }
    }

    #[DataProvider('itemValueDecisions')]
    public function test_collection_observations_protect_only_optimistic_item_values(
        string $backend,
        string $read,
        bool $save,
        bool $changeQuantity,
    ): void {
        $fixture = $this->stateFixture($backend, [OrderWithLinesState::class]);
        $store = $fixture->store;
        $initial = new OrderWithLinesState('one', 'pending', [new OrderLineState('line', 'SKU', 1)]);
        $store->save($initial);
        $fixture->flush();

        $order = match ($read) {
            'observe' => $store->observe(OrderWithLinesState::class, 'one')->await(),
            'observeMany' => $store->observeMany(OrderWithLinesState::class, ['one'])->await()[0],
            'expect' => $store->load(OrderWithLinesState::class, 'one')->await(),
        };
        static::assertEquals($initial, $order);
        if ('expect' === $read) {
            static::assertFalse($fixture->unitOfWork->hasPendingChanges());
            $store->expect($order);
        }

        [$competitor, $registry] = $fixture->newStore([OrderWithLinesState::class]);
        $changed = new OrderWithLinesState('one', 'pending', [
            $changeQuantity ? new OrderLineState('line', 'SKU', 2) : new OrderLineState('line', 'NEW', 1),
        ]);
        $competitor->save($changed);
        $fixture->flush($registry);

        if ($save) {
            $store->save(new OrderWithLinesState('one', 'shipped', $order->lines));
        }
        if ($changeQuantity) {
            $this->expectException(ConcurrencyException::class);
        }
        try {
            $fixture->flush();
        } finally {
            $fixture->unitOfWork->clear();
            static::assertEquals($changed, $store->load(OrderWithLinesState::class, 'one')->await());
        }
    }

    public static function identifiers(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach (['string', 'integer', 'composite'] as $idType) {
                yield $name . ' ' . $idType => [$backend, $idType, false];
                yield $name . ' ' . $idType . ' by state' => [$backend, $idType, true];
            }
        }
    }

    #[DataProvider('identifiers')]
    public function test_deletion_removes_only_the_owner_and_its_declared_collections(
        string $backend,
        string $idType,
        bool $byState,
    ): void {
        $fixture = $this->stateFixture($backend, [
            OrderWithLinesState::class,
            CompositeOrderState::class,
            CounterState::class,
        ]);
        [$state, $other, $id, $otherId] = match ($idType) {
            'string' => [
                new OrderWithLinesState('one', 'pending', [new OrderLineState('same', 'SKU', 1)]),
                new OrderWithLinesState('two', 'pending', [new OrderLineState('same', 'OTHER', 2)]),
                'one',
                'two',
            ],
            'integer' => [new CounterState(1, 3), new CounterState(2, 4), 1, 2],
            'composite' => [
                new CompositeOrderState(new CompositeOrderId('acme', 'one'), [new CompositeLineState(
                    new CompositeLineId('SKU', 'blue'),
                    1,
                )]),
                new CompositeOrderState(new CompositeOrderId('globex', 'one'), [new CompositeLineState(
                    new CompositeLineId('SKU', 'blue'),
                    2,
                )]),
                new CompositeOrderId('acme', 'one'),
                new CompositeOrderId('globex', 'one'),
            ],
        };
        $store = $fixture->store;
        $store->save($state);
        $store->save($other);
        $fixture->flush();
        $fixture->unitOfWork->clear();
        [$committed] = $fixture->newStore([$state::class]);

        if ($byState) {
            $store->deleteState($state);
        } else {
            $store->delete($state::class, $id);
            $store->delete($state::class, $id);
        }
        static::assertNull($store->load($state::class, $id)->await());
        static::assertNull($store->observe($state::class, $id)->await());
        static::assertFalse($store->observeExists($state::class, $id)->await());
        static::assertTrue($fixture->unitOfWork->hasPendingChanges());
        static::assertEquals($state, $committed->load($state::class, $id)->await());

        $fixture->flush();
        $fixture->unitOfWork->clear();
        static::assertNull($store->load($state::class, $id)->await());
        static::assertEquals($other, $store->load($state::class, $otherId)->await());
        $normalizedId = is_object($id) ? ['tenantId' => $id->tenantId, 'orderNumber' => $id->orderNumber] : $id;
        foreach ($fixture->metadata->metadataFor($state::class)->collections as $collection) {
            static::assertSame([], $fixture->collectionRows($collection, $normalizedId));
        }
    }

    public static function deletionDecisions(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach ([
                'root value',
                'root value after buffered save',
                'root deletion',
                'collection addition',
                'empty collection addition',
                'collection removal',
                'item value change',
                'missing row',
            ] as $change) {
                yield $name . ' ' . $change => [$backend, 'observe', $change, true];
            }
            yield $name . ' blind deletion imposes membership' => [$backend, null, 'blind additions', false];
            yield $name . ' presence only ignores values and membership' => [
                $backend,
                'observeExists',
                'root and collection change',
                false,
            ];
            yield $name . ' excluded item column' => [$backend, 'observe', 'excluded item change', false];
        }
    }

    #[DataProvider('deletionDecisions')]
    public function test_owner_deletion_protects_only_observed_dependencies_and_rolls_back_conflicts(
        string $backend,
        ?string $read,
        string $change,
        bool $conflict,
    ): void {
        $fixture = $this->stateFixture($backend, [OrderWithLinesState::class]);
        $initial = new OrderWithLinesState(
            'one',
            'pending',
            in_array($change, ['empty collection addition', 'blind additions'], true)
                ? []
                : [new OrderLineState('line', 'SKU', 1)],
        );
        if ('missing row' !== $change) {
            $fixture->store->save($initial);
            $fixture->flush();
            $fixture->unitOfWork->clear();
            if (null !== $read) {
                $fixture->store->$read(OrderWithLinesState::class, 'one');
            }
        }
        if ('root value after buffered save' === $change) {
            $fixture->store->save(new OrderWithLinesState('one', 'prepared', [new OrderLineState('new', 'NEW', 2)]));
        }
        $fixture->store->delete(OrderWithLinesState::class, 'one');
        [$competitor, $registry] = $fixture->newStore([OrderWithLinesState::class]);
        $competitor->observe(OrderWithLinesState::class, 'one')->await();
        match ($change) {
            'root value', 'root value after buffered save' => $competitor->save(
                new OrderWithLinesState('one', 'paid', $initial->lines),
            ),
            'root deletion' => $competitor->delete(OrderWithLinesState::class, 'one'),
            'collection addition', 'empty collection addition' => $competitor->save(new OrderWithLinesState(
                'one',
                'pending',
                [...$initial->lines, new OrderLineState('late', 'LATE', 2)],
            )),
            'collection removal' => $competitor->save(new OrderWithLinesState('one', 'pending', [])),
            'blind additions', 'root and collection change' => $competitor->save(new OrderWithLinesState(
                'one',
                'changed',
                [new OrderLineState('late', 'LATE', 2)],
            )),
            'item value change' => $competitor->save(new OrderWithLinesState('one', 'pending', [new OrderLineState(
                'line',
                'SKU',
                2,
            )])),
            'excluded item change' => $competitor->save(new OrderWithLinesState('one', 'pending', [new OrderLineState(
                'line',
                'CHANGED',
                1,
            )])),
            default => null,
        };
        $fixture->flush($registry);
        $registry->clear();
        $expected = $competitor->load(OrderWithLinesState::class, 'one')->await();
        if ($conflict) {
            $this->expectException(ConcurrencyException::class);
        }
        try {
            $fixture->flush();
        } finally {
            $fixture->unitOfWork->clear();
            static::assertEquals(
                $conflict ? $expected : null,
                $fixture->store->load(OrderWithLinesState::class, 'one')->await(),
            );
            if (!$conflict) {
                static::assertSame(
                    [],
                    $fixture->collectionRows(
                        $fixture->metadata->metadataFor(OrderWithLinesState::class)->collections['lines'],
                        'one',
                    ),
                );
            }
        }
    }
}
