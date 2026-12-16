<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use Ultra\Events\EventsExtension;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\EventHandler;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\OrderReadyToShip;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\PaymentReceived;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentProgress;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentSaga;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentSchema;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\StockReserved;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\Testing\UltraLightContainer;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class SagaTest extends DecisionTestCase
{
    public function test_events_in_either_order_advance_only_their_own_shipment_and_duplicates_do_not_reopen_it(): void
    {
        $container = $this->shipmentApplication();
        $bus = $container->get('test.events');
        $states = $container->get('test.state_store');
        $worker = $container->get(QueueWorker::class);
        $shipments = $container->get(ReadyShipments::class);

        $bus->publish(new PaymentReceived('a'));
        $bus->publish(new StockReserved('b'));
        $bus->publish(new PaymentReceived('a'));
        static::assertEquals(new ShipmentProgress('a', true, false), $states->load(ShipmentProgress::class, 'a'));
        static::assertEquals(new ShipmentProgress('b', false, true), $states->load(ShipmentProgress::class, 'b'));
        static::assertSame(0, $worker->drain());

        $bus->publish(new StockReserved('a'));
        $bus->publish(new PaymentReceived('b'));
        $bus->publish(new StockReserved('a'));
        $bus->publish(new PaymentReceived('b'));
        static::assertEquals(new ShipmentProgress('a', true, true), $states->load(ShipmentProgress::class, 'a'));
        static::assertEquals(new ShipmentProgress('b', true, true), $states->load(ShipmentProgress::class, 'b'));
        static::assertSame([], $shipments->orderIds);
        static::assertSame(2, $worker->drain());
        static::assertSame(['a', 'b'], $shipments->orderIds);
    }

    public function test_concurrent_first_events_conflict_and_the_retry_resumes_from_the_committed_fact(): void
    {
        $database = new InMemoryRowDatabase();
        $payments = $this->shipmentApplication($database);
        $stock = $this->shipmentApplication($database);
        $bus = $payments->get('test.events');

        try {
            $payments->get('test.work')->run(function () use ($bus, $stock): void {
                $bus->publish(new PaymentReceived('a'));
                // Stock commits its first observation before the payment can flush.
                $stock->get('test.events')->publish(new StockReserved('a'));
            });
            static::fail('The stale payment decision must not overwrite the reservation.');
        } catch (ConcurrencyException) {
            $states = $payments->get('test.state_store');
            static::assertEquals(new ShipmentProgress('a', false, true), $states->load(ShipmentProgress::class, 'a'));
        }

        $bus->publish(new PaymentReceived('a'));
        static::assertSame(1, $payments->get(QueueWorker::class)->drain());
        static::assertSame(['a'], $payments->get(ReadyShipments::class)->orderIds);
    }

    public function test_rollback_after_flush_restores_progress_and_discards_the_queued_reaction_before_retry(): void
    {
        $container = $this->shipmentApplication();
        $bus = $container->get('test.events');
        $work = $container->get('test.work');
        $worker = $container->get(QueueWorker::class);
        $bus->publish(new StockReserved('a'));

        $work->run(function () use ($bus, $work): void {
            $bus->publish(new PaymentReceived('a'));
            $work->flush();
            $work->markRollbackOnly();
        });

        $states = $container->get('test.state_store');
        static::assertEquals(new ShipmentProgress('a', false, true), $states->load(ShipmentProgress::class, 'a'));
        static::assertSame(0, $worker->drain());

        $bus->publish(new PaymentReceived('a'));
        static::assertSame(1, $worker->drain());
        static::assertSame(['a'], $container->get(ReadyShipments::class)->orderIds);
    }

    private function shipmentApplication(InMemoryRowDatabase $database = new InMemoryRowDatabase()): UltraLightContainer
    {
        $storage = new InMemoryStorage();

        return $this
            ->application([
                ShipmentSchema::class,
                ShipmentProgress::class,
                ShipmentSaga::class,
                PaymentReceived::class,
                StockReserved::class,
                OrderReadyToShip::class,
            ], database: $database)
            ->withBundle(new EventsExtension(), new UnitOfWorkExtension(), new QueueExtension())
            ->withService($storage)
            ->withService(new InMemoryTransactionManager($storage, $database), TransactionManager::class)
            ->withService(new ReadyShipments())
            ->withAlias('test.events', EventBusInterface::class)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
    }
}

final class ReadyShipments
{
    /** @var list<string> */
    public array $orderIds = [];

    #[EventHandler]
    #[Asynchronous]
    public function record(OrderReadyToShip $event): void
    {
        $this->orderIds[] = $event->orderId;
    }
}
