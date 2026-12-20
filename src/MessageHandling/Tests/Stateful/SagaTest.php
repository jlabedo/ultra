<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use Ultra\Events\EventsExtension;
use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\Testing\DecisionScenario;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ExpireReservation;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\PaymentReceived;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentProgress;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentSaga;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipmentSchema;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\ShipOrder;
use Ultra\StatefulMessageHandling\Tests\Example\Shipment\StockReserved;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\Testing\UltraLightContainer;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class SagaTest extends DecisionTestCase
{
    public function test_a_scenario_can_resume_stored_progress_and_observe_the_queue_before_delivery(): void
    {
        $container = $this->shipmentApplication();
        $scenario = $container->get('test.scenario');
        $shipments = $container->get(ShipOrderHandler::class);

        $scenario
            ->givenStates(new ShipmentProgress('a', paid: false, stockReserved: true))
            ->whenPublished(new PaymentReceived('a'))
            ->thenState('a', new ShipmentProgress('a', true, true))
            ->thenQueued(new ShipOrder('a'));
        static::assertSame([], $shipments->orderIds);

        $scenario->whenPublished(new PaymentReceived('a'))->thenQueued();
        $scenario->whenDrained()->thenReturned(1);
        static::assertSame(['a'], $shipments->orderIds);
    }

    public function test_a_top_level_send_flushes_its_schedule_and_observations_do_not_consume_deliveries(): void
    {
        $container = $this->shipmentApplication();
        $scenario = $container->get('test.scenario');
        $command = new ShipOrder('a');
        $step = $scenario->whenSent($command, AsyncDispatch::delayedBy(Duration::seconds(3))->asContext());
        $step->thenReturned(null)->thenQueued($command);
        $scenario->whenDrained(after: Duration::seconds(2))->thenReturned(0);
        $scenario->whenDrained(after: Duration::seconds(1))->thenReturned(1);
        $step->thenQueued($command);
        static::assertSame(['a'], $container->get(ShipOrderHandler::class)->orderIds);
    }

    public function test_a_scenario_cannot_join_an_unfinished_work_scope(): void
    {
        $container = $this->shipmentApplication();
        $scenario = $container->get('test.scenario');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('idle unit of work');
        $container->get('test.work')->run(static fn() => $scenario->whenPublished(new StockReserved('a')));
    }

    public function test_a_drain_cannot_move_the_clock_backwards(): void
    {
        $scenario = $this->shipmentApplication()->get('test.scenario');

        $this->expectException(\InvalidArgumentException::class);
        $scenario->whenDrained(after: Duration::microseconds(-1));
    }

    public function test_events_in_either_order_advance_only_their_own_shipment_and_duplicates_do_not_reopen_it(): void
    {
        $container = $this->shipmentApplication();
        $bus = $container->get('test.events');
        $states = $container->get('test.state_store');
        $worker = $container->get(QueueWorker::class);
        $shipments = $container->get(ShipOrderHandler::class);

        $bus->publish(new PaymentReceived('a'));
        $bus->publish(new StockReserved('b'));
        $bus->publish(new PaymentReceived('a'));
        static::assertEquals(
            new ShipmentProgress('a', true, false),
            $states->load(ShipmentProgress::class, 'a')->await(),
        );
        static::assertEquals(
            new ShipmentProgress('b', false, true),
            $states->load(ShipmentProgress::class, 'b')->await(),
        );
        static::assertSame(0, $worker->drain());

        $bus->publish(new StockReserved('a'));
        $bus->publish(new PaymentReceived('b'));
        $bus->publish(new StockReserved('a'));
        $bus->publish(new PaymentReceived('b'));
        static::assertEquals(
            new ShipmentProgress('a', true, true),
            $states->load(ShipmentProgress::class, 'a')->await(),
        );
        static::assertEquals(
            new ShipmentProgress('b', true, true),
            $states->load(ShipmentProgress::class, 'b')->await(),
        );
        static::assertSame([], $shipments->orderIds);
        static::assertSame(2, $worker->drain());
        static::assertSame(['a', 'b'], $shipments->orderIds);

        // Only B needed a deadline. Its payment has made that delivery obsolete.
        $container->get(ClockInterface::class)->sleep(Duration::minutes(30));
        static::assertSame(1, $worker->drain());
        static::assertEquals(
            new ShipmentProgress('b', true, true),
            $states->load(ShipmentProgress::class, 'b')->await(),
        );
        static::assertSame(['a', 'b'], $shipments->orderIds);
    }

    public function test_an_unpaid_reservation_expires_once_and_late_events_cannot_reopen_it(): void
    {
        $container = $this->shipmentApplication();
        $scenario = $container->get('test.scenario');
        $reserved = new ShipmentProgress('a', paid: false, stockReserved: true);
        $scenario
            ->whenPublished(new StockReserved('a'))
            ->thenState('a', $reserved)
            ->thenQueued(new ExpireReservation('a'));
        $scenario->whenDrained(after: Duration::minutes(29))->thenReturned(0);
        $scenario->whenPublished(new StockReserved('a'))->thenQueued()->thenState('a', $reserved);

        $expired = new ShipmentProgress('a', paid: false, stockReserved: false, expired: true);
        $scenario->whenDrained(after: Duration::minutes(1))->thenReturned(1)->thenState('a', $expired);
        $scenario->whenPublished(new PaymentReceived('a'))->thenQueued();
        $scenario->whenPublished(new StockReserved('a'))->thenQueued();
        $scenario->whenDrained(after: Duration::minutes(30))->thenReturned(0)->thenState('a', $expired);
        static::assertSame([], $container->get(ShipOrderHandler::class)->orderIds);
    }

    public function test_rolling_back_the_reservation_after_flush_discards_its_deadline(): void
    {
        $container = $this->shipmentApplication();
        $bus = $container->get('test.events');
        $work = $container->get('test.work');
        $work->run(function () use ($bus, $work): void {
            $bus->publish(new StockReserved('a'));
            $work->flush();
            $work->markRollbackOnly();
        });

        $container->get(ClockInterface::class)->sleep(Duration::minutes(30));
        static::assertNull($container->get('test.state_store')->load(ShipmentProgress::class, 'a')->await());
        static::assertSame(0, $container->get(QueueWorker::class)->drain());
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
            static::assertEquals(
                new ShipmentProgress('a', false, true),
                $states->load(ShipmentProgress::class, 'a')->await(),
            );
        }

        $bus->publish(new PaymentReceived('a'));
        static::assertSame(1, $payments->get(QueueWorker::class)->drain());
        static::assertSame(['a'], $payments->get(ShipOrderHandler::class)->orderIds);
    }

    public function test_rollback_after_flush_restores_progress_and_discards_the_queued_command_before_retry(): void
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
        static::assertEquals(
            new ShipmentProgress('a', false, true),
            $states->load(ShipmentProgress::class, 'a')->await(),
        );
        static::assertSame(0, $worker->drain());

        $bus->publish(new PaymentReceived('a'));
        static::assertSame(1, $worker->drain());
        static::assertSame(['a'], $container->get(ShipOrderHandler::class)->orderIds);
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
                ShipOrder::class,
                ExpireReservation::class,
                DecisionScenario::class,
            ], database: $database)
            ->withBundle(new EventsExtension(), new UnitOfWorkExtension(), new QueueExtension())
            ->withService(new StatickClock(new \DateTimeImmutable('2026-03-04T05:06:07Z')), ClockInterface::class)
            ->withService($storage)
            ->withService(new InMemoryTransactionManager($storage, $database), TransactionManager::class)
            ->withService(new ShipOrderHandler())
            ->withAlias('test.events', EventBusInterface::class)
            ->withAlias('test.scenario', DecisionScenario::class)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
    }
}

final class ShipOrderHandler
{
    /** @var list<string> */
    public array $orderIds = [];

    #[Handles]
    #[Asynchronous('order.ship')]
    public function ship(ShipOrder $command): void
    {
        $this->orderIds[] = $command->orderId;
    }
}
