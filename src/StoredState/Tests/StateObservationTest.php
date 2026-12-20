<?php

declare(strict_types=1);

namespace Ultra\StateStore\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\StateStore\Tests\Support\StateStoreTestCase;
use Ultra\Testing\PostgresTestSupport;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal */
final class StateObservationTest extends StateStoreTestCase
{
    #[DataProvider('backends')]
    public function test_accepting_a_prepared_state_protects_only_its_own_collection(string $backend): void
    {
        $class = OrderWithLinesState::class;
        $fixture = $this->stateFixture($backend, [$class]);
        $first = new OrderWithLinesState('one', 'draft', [new OrderLineState('line', 'abc', 1)]);
        $second = new OrderWithLinesState('two', 'draft', []);
        $fixture->store->save($first);
        $fixture->store->save($second);
        $fixture->flush();
        $fixture->unitOfWork->clear();

        [$read, $checks] = $fixture->store->prepareObservations($class, ['one', 'missing', 'two']);
        static::assertEquals([$first, null, $second], $read->await());
        static::assertFalse($fixture->unitOfWork->hasPendingChanges());
        $checks->accept(0);
        [$other, $unit] = $fixture->newStore([$class]);
        $other->save(new OrderWithLinesState('two', 'sent', [new OrderLineState('added', 'abc', 2)]));
        $fixture->flush($unit);
        $fixture->flush();
        $fixture->unitOfWork->clear();

        [$read, $checks] = $fixture->store->prepareObservations($class, ['missing', 'one']);
        static::assertEquals([null, $first], $read->await());
        $checks->accept(1);
        $other->save(new OrderWithLinesState('one', 'draft', [new OrderLineState('line', 'abc', 2)]));
        $fixture->flush($unit);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    #[DataProvider('backends')]
    public function test_prepared_observations_protect_the_stored_input_of_a_buffered_increment(string $backend): void
    {
        $class = CounterState::class;
        $fixture = $this->stateFixture($backend, [$class]);
        $fixture->store->save(new CounterState(1, 3));
        $fixture->flush();
        $fixture->unitOfWork->clear();

        $rows = $fixture->rowSets->tableFor($fixture->metadata->metadataFor($class));
        $rows->withKey(1)->incrementColumn('count', 2);
        [$read, $checks] = $fixture->store->prepareObservations($class, [1]);
        static::assertEquals([new CounterState(1, 5)], $read->await());
        $checks->accept(0);
        [$other, $unit] = $fixture->newStore([$class]);
        $other->save(new CounterState(1, 7));
        $fixture->flush($unit);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }

    public function test_a_pipeline_preserves_read_order_and_finishes_discarded_collection_observations(): void
    {
        $class = OrderWithLinesState::class;
        $fixture = $this->stateFixture('postgres', [$class]);
        static::assertInstanceOf(\Doctrine\DBAL\Connection::class, $fixture->storage);
        $db = PostgresTestSupport::sql($fixture->storage);
        [$store, $unit, $sets] = $fixture->newStore([$class], sql: $db);
        $order = new OrderWithLinesState('one', 'draft', [new OrderLineState('line', 'abc', 1)]);
        $store->save($order);
        $fixture->flush($unit);
        $table = $sets->tableFor($fixture->metadata->metadataFor($class));

        $handle = $table->withKey('one');
        $before = $handle->get(['status']);
        $loaded = $store->loadMany($class, ['one', 'missing']);
        $handle->setColumn('status', 'sent');
        static::assertSame(['status' => 'draft'], $before->await());
        static::assertEquals([$order, null], $loaded->await());
        static::assertSame(['status' => 'sent'], $handle->get(['status'])->await());
        $unit->clear();

        $store->observe($class, 'one');
        static::assertTrue($unit->hasPendingChanges());
        $fixture->storage->executeStatement('UPDATE order_lines SET quantity = 2');
        $this->expectException(ConcurrencyException::class);
        $fixture->flush($unit);
    }

    #[DataProvider('backends')]
    public function test_exists_reads_only_presence_without_hydration_or_expectations(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [OrderIdentityState::class, OrderWithLinesState::class]);
        $fixture->store->save(new OrderIdentityState('one'));
        $fixture->flush();
        $fixture->unitOfWork->clear();

        // The root is present, but its missing status prevents state hydration.
        static::assertTrue($fixture->store->exists(OrderWithLinesState::class, 'one')->await());
        static::assertFalse($fixture->store->exists(OrderWithLinesState::class, 'missing')->await());
        static::assertFalse($fixture->unitOfWork->hasPendingChanges());

        [$competitor, $registry] = $fixture->newStore([OrderIdentityState::class]);
        $competitor->delete(OrderIdentityState::class, 'one');
        $fixture->flush($registry);
        $fixture->flush();
        static::assertFalse($fixture->store->exists(OrderWithLinesState::class, 'one')->await());
    }

    #[DataProvider('backends')]
    public function test_scoped_roots_and_collections_share_visibility_and_deletion(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [ProjectState::class]);
        $store = $fixture->store;
        $a = ['organizationId' => 'a'];
        $b = ['organizationId' => 'b'];
        $project = new ProjectState('p', 'a', 'title', [new TaskState('t', 'first')]);
        $store->expectMissing(ProjectState::class, 'p', $a);
        $store->save($project);
        static::assertTrue($store->exists(ProjectState::class, 'p', $a)->await());
        static::assertFalse($store->observeExists(ProjectState::class, 'p', $b)->await());
        $fixture->flush();
        static::assertEquals([$project, $project], $store->observeMany(ProjectState::class, ['p', 'p'], $a)->await());
        static::assertSame([null], $store->observeMany(ProjectState::class, ['p'], $b)->await());
        $visible = $store->observe(ProjectState::class, 'p', $a);
        $hidden = $store->load(ProjectState::class, 'p', $b);
        static::assertNull($hidden->await());
        static::assertEquals($project, $visible->await());
        $store->expect($project);
        $fixture->flush();
        $store->delete(ProjectState::class, 'p', $b);
        static::assertEquals($project, $store->load(ProjectState::class, 'p', $a)->await());
        try {
            $fixture->flush();
            static::fail('A different scope cannot delete the project.');
        } catch (ConcurrencyException) {
            $fixture->unitOfWork->clear();
        }
        static::assertEquals($project, $store->load(ProjectState::class, 'p', $a)->await());
        $store->deleteState($project);
        $fixture->flush();
        static::assertFalse($store->exists(ProjectState::class, 'p', $a)->await());
    }

    public function test_collection_reconciliation_rejects_competing_scopes_for_the_same_item(): void
    {
        $fixture = $this->stateFixture('memory', [ProjectState::class]);
        $project = new ProjectState('p', 'a', 'title', [new TaskState('t', 'first')]);
        $fixture->store->save($project);
        $collection = $fixture->metadata->metadataFor(ProjectState::class)->collections['tasks'];
        $owner = $collection->ownerKey('p', ['tenant' => 'b']);
        $this->expectException(ConcurrencyException::class);
        $fixture->rowSets->reconcileCollection($collection, $owner, [new \Ultra\MappedTable\MappedRow(
            $collection->itemKey(['taskId' => 't'], $owner),
            ['title' => 'second'],
        )]);
    }

    #[DataProvider('backends')]
    public function test_a_scoped_miss_does_not_make_another_organizations_id_available(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [ProjectState::class]);
        $store = $fixture->store;
        $first = new ProjectState('p', 'a', 'original', [new TaskState('task', 'first')]);
        $store->save($first);
        $fixture->flush();
        static::assertNull($store->observe(ProjectState::class, 'p', scope: ['organizationId' => 'b'])->await());
        $store->save(new ProjectState('p', 'b', 'other', []));
        try {
            $fixture->flush();
            static::fail('An insertion must respect the global primary key.');
        } catch (ConcurrencyException) {
            $fixture->unitOfWork->clear();
        }
        static::assertEquals($first, $store->load(ProjectState::class, 'p', scope: ['organizationId' => 'a'])->await());
        static::assertNull($store->load(ProjectState::class, 'p', scope: ['organizationId' => 'b'])->await());
    }

    public function test_expectation_from_one_state_class_can_guard_save_of_another_on_same_row(): void
    {
        [$database, , $store, $unitOfWork] = $this->newStore([OrderState::class, OrderStatusView::class]);
        $database->seedRow('orders', 'order_id', [
            'order_id' => 'order-123',
            'status' => 'pending',
            'note' => 'draft',
        ]);

        $view = $store->load(OrderStatusView::class, 'order-123')->await();
        static::assertInstanceOf(OrderStatusView::class, $view);

        $store->expect($view);
        $store->save(new OrderState('order-123', 'shipped', 'confirmed'));
        $this->flush($database, $unitOfWork);

        static::assertSame(
            [
                'status' => 'shipped',
                'note' => 'confirmed',
            ],
            $database->row('orders', 'order_id', 'order-123', ['status', 'note']),
        );
    }

    public static function valueObservations(): iterable
    {
        yield 'read-only explicit expectation' => ['expect', false];
        yield 'explicit expectation followed by save' => ['expect', true];
        yield 'read-only observation' => ['observe', false];
    }

    #[DataProvider('valueObservations')]
    public function test_value_observations_guard_storage_even_without_a_save(string $read, bool $save): void
    {
        [$database, , $store, $registry] = $this->newStore([OrderState::class]);
        $database->seedRow('orders', 'order_id', ['order_id' => 'order-123', 'status' => 'pending', 'note' => null]);
        $state = 'observe' === $read
            ? $store->observe(OrderState::class, 'order-123')->await()
            : $store->load(OrderState::class, 'order-123')->await();
        static::assertEquals(new OrderState('order-123', 'pending', null), $state);
        if ('expect' === $read) {
            $store->expect($state);
        }
        static::assertFalse($database->isTransactionActive());
        static::assertTrue($registry->hasPendingChanges());
        $this->flush($database, $registry);
        static::assertSame('pending', $database->row('orders', 'order_id', 'order-123')['status']);
        static::assertFalse($registry->hasPendingChanges());
        $store->expect($state);
        if ($save) {
            $store->save($state->withOrderStatus('shipped'));
        }
        $database->writeRow('orders', 'order_id', ['order_id' => 'order-123', 'status' => 'paid', 'note' => null]);
        $this->expectException(ConcurrencyException::class);
        $this->flush($database, $registry);
    }

    public static function missingObservations(): iterable
    {
        foreach (['expectMissing', 'observe', 'observeExists'] as $read) {
            yield $read . ' without save' => [$read, false];
            yield $read . ' followed by own creation' => [$read, true];
        }
    }

    #[DataProvider('missingObservations')]
    public function test_missing_observations_neither_write_nor_lose_the_absence_expectation(
        string $read,
        bool $save,
    ): void {
        [$database, , $store, $registry] = $this->newStore([OrderState::class]);
        $result = $store->$read(OrderState::class, 'order-123')?->await();
        static::assertSame('observeExists' === $read ? false : null, $result);
        static::assertTrue($registry->hasPendingChanges());
        $this->flush($database, $registry);
        static::assertNull($store->load(OrderState::class, 'order-123')->await());
        static::assertFalse($registry->hasPendingChanges());
        $store->$read(OrderState::class, 'order-123')?->await();
        if ($save) {
            $store->save(new OrderState('order-123', 'pending', null));
            static::assertTrue($store->observeExists(OrderState::class, 'order-123')->await());
        }
        $database->seedRow('orders', 'order_id', ['order_id' => 'order-123', 'status' => 'competing', 'note' => null]);
        $this->expectException(ConcurrencyException::class);
        $this->flush($database, $registry);
    }

    public static function presenceObservations(): iterable
    {
        yield 'existence selects only identity without hydrating collections' => [
            'observeExists',
            OrderWithLinesState::class,
        ];
        yield 'identity-only observation' => ['observe', OrderIdentityState::class];
        yield 'non-optimistic columns' => ['observe', OrderUnwatchedState::class];
        yield 'non-optimistic columns in a group' => ['observeMany', OrderUnwatchedState::class];
    }

    #[DataProvider('presenceObservations')]
    public function test_presence_observations_ignore_values_and_collections_but_reject_deletion(
        string $read,
        string $class,
    ): void {
        [$database, , $store, $registry] = $this->newStore([$class]);
        // A presence-only read cannot hydrate OrderWithLinesState: its status is absent.
        $database->seedRow('orders', 'order_id', [
            'order_id' => 'order-123',
            ...('observeExists' === $read ? [] : ['status' => 'pending']),
        ]);
        $readState = static fn() => 'observeMany' === $read
            ? $store->observeMany($class, ['order-123'])->await()[0]
            : $store->$read($class, 'order-123')->await();
        $result = $readState();
        static::assertSame(
            'observeExists' === $read ? true : 'order-123',
            is_object($result) ? $result->orderId : $result,
        );
        static::assertFalse($database->isTransactionActive());
        static::assertTrue($registry->hasPendingChanges());
        $database->writeRow('orders', 'order_id', ['order_id' => 'order-123', 'status' => 'paid']);
        $database->seedRow('order_lines', 'line_id', [
            'order_id' => 'order-123',
            'line_id' => 'new',
            'sku' => 'SKU',
            'quantity' => 1,
        ]);
        $this->flush($database, $registry);
        static::assertSame('paid', $database->row('orders', 'order_id', 'order-123')['status']);
        static::assertFalse($registry->hasPendingChanges());
        $readState();
        $database->deleteRowByKey('orders', new \Ultra\MappedTable\MappedKey(['order_id' => 'order-123']));
        $this->expectException(ConcurrencyException::class);
        $this->flush($database, $registry);
    }

    public static function clearableObservations(): iterable
    {
        yield 'presence' => ['observeExists'];
        yield 'identity-only state' => ['observe'];
    }

    #[DataProvider('clearableObservations')]
    public function test_clear_discards_observations_after_own_creation(string $read): void
    {
        [$database, , $store, $registry] = $this->newStore([OrderIdentityState::class]);
        $store->$read(OrderIdentityState::class, 'order-123')->await();
        $store->save(new OrderIdentityState('order-123'));
        static::assertTrue($store->observeExists(OrderIdentityState::class, 'order-123')->await());
        $this->flush($database, $registry);
        $registry->clear();
        $store->$read(OrderIdentityState::class, 'order-123')->await();
        $registry->clear();
        $database->deleteRowByKey('orders', new \Ultra\MappedTable\MappedKey(['order_id' => 'order-123']));
        static::assertFalse($registry->hasPendingChanges());
        $this->flush($database, $registry);
        static::assertNull($store->load(OrderIdentityState::class, 'order-123')->await());
    }

    public static function absenceDecisions(): iterable
    {
        foreach (self::backends() as $name => [$backend]) {
            foreach ([false, true] as $insert) {
                yield $name . ($insert ? ' cancelled insertion' : ' observed absence') => [$backend, $insert];
            }
        }
    }

    #[DataProvider('absenceDecisions')]
    public function test_deletion_retains_absence_expectations_and_cancels_own_insertions(
        string $backend,
        bool $insert,
    ): void {
        $fixture = $this->stateFixture($backend, [OrderWithLinesState::class]);
        static::assertNull($fixture->store->observe(OrderWithLinesState::class, 'one')->await());
        if ($insert) {
            $fixture->store->save(new OrderWithLinesState('one', 'pending', [new OrderLineState('line', 'SKU', 1)]));
        }
        $fixture->store->delete(OrderWithLinesState::class, 'one');
        static::assertNull($fixture->store->load(OrderWithLinesState::class, 'one')->await());
        $fixture->flush();
        static::assertSame(
            [],
            $fixture->collectionRows(
                $fixture->metadata->metadataFor(OrderWithLinesState::class)->collections['lines'],
                'one',
            ),
        );

        static::assertFalse($fixture->unitOfWork->hasPendingChanges());
        $fixture->store->observe(OrderWithLinesState::class, 'one')->await();
        $fixture->store->delete(OrderWithLinesState::class, 'one');
        [$competitor, $registry] = $fixture->newStore([OrderWithLinesState::class]);
        $competitor->save(new OrderWithLinesState('one', 'competing', []));
        $fixture->flush($registry);
        $this->expectException(ConcurrencyException::class);
        try {
            $fixture->flush();
        } finally {
            static::assertSame('competing', $competitor->load(OrderWithLinesState::class, 'one')->await()->status);
        }
    }

    #[DataProvider('backends')]
    public function test_deletion_preserves_expectations_registered_through_another_state_view(string $backend): void
    {
        $fixture = $this->stateFixture($backend, [OrderState::class, OrderStatusView::class]);
        $fixture->store->save(new OrderState('one', 'pending', 'draft'));
        $fixture->flush();
        $fixture->unitOfWork->clear();
        $fixture->store->observe(OrderState::class, 'one')->await();
        $fixture->store->delete(OrderStatusView::class, 'one');
        [$competitor, $registry] = $fixture->newStore([OrderState::class]);
        $competitor->save(new OrderState('one', 'pending', 'changed'));
        $fixture->flush($registry);
        $this->expectException(ConcurrencyException::class);
        $fixture->flush();
    }
}
