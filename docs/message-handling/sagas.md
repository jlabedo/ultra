# Sagas

An order can ship once payment has cleared and stock is reserved. Either event can arrive
first. A [saga](../../GLOSSARY.md) remembers the first fact and decides whether to act when
the next event arrives.

Put `#[EventHandler]` and `#[DecisionHandler]` on the same method. The first subscribes it to
the event bus. The second loads the decision state and applies the returned effects, even
though `EventBusInterface::publish()` returns `void`. The saga needs no base class or separate
command.

## Identify one shipment

The [shipment example](../../src/MessageHandling/Tests/Stateful/Example/Shipment) assumes one
shipment per order. Its [stored state](../stored-state/mapping.md) contains just the two facts
needed for that decision.

```php
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

#[State(table: 'shipment_progress')]
final readonly class ShipmentProgress
{
    public function __construct(
        #[StateId]
        public string $orderId,
        public bool $paid,
        public bool $stockReserved,
    ) {}
}
```

Use an identity that survives independent publications and retries. Here `StockReserved::$orderId`
matches the state ID by convention. The payment system calls the same value `orderReference`,
so its handler binds that property explicitly. The [message correlation ID](README.md) tracks
related messages and can differ between these two publications. For split shipments, choose
a key that also distinguishes the shipment.

## Decide on each event

Both event handlers in [ShipmentSaga](../../src/MessageHandling/Tests/Stateful/Example/Shipment/ShipmentSaga.php)
accept a nullable state so either event can start the process. Each method ignores facts it
has already recorded and preserves the other fact when updating progress.

```php
use Ultra\MessageHandling\Attribute\EventHandler;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;

final class ShipmentSaga
{
    #[EventHandler]
    #[DecisionHandler]
    public function onPaymentReceived(
        PaymentReceived $event,
        #[BindTo('orderReference')]
        ?ShipmentProgress $progress,
    ): array {
        if ($progress?->paid) {
            return [];
        }

        return $this->advance(
            new ShipmentProgress($event->orderReference, paid: true, stockReserved: $progress?->stockReserved ?? false),
        );
    }

    #[EventHandler]
    #[DecisionHandler]
    public function onStockReserved(StockReserved $event, ?ShipmentProgress $progress): array
    {
        if ($progress?->stockReserved) {
            return [];
        }

        return $this->advance(
            new ShipmentProgress($event->orderId, paid: $progress?->paid ?? false, stockReserved: true),
        );
    }

    private function advance(ShipmentProgress $next): array
    {
        return $next->paid && $next->stockReserved ? [$next, new OrderReadyToShip($next->orderId)] : [$next];
    }
}
```

| Publication | Progress after commit | New event |
| --- | --- | --- |
| `$bus->publish(new PaymentReceived('a'))` | Order A paid | None |
| `$bus->publish(new StockReserved('b'))` | Order B reserved | None |
| `$bus->publish(new StockReserved('a'))` | Order A paid and reserved | `OrderReadyToShip('a')` |
| `$bus->publish(new StockReserved('a'))` | Unchanged | None |

The guards in the handlers make repeated deliveries harmless. Keep the completed row while late
deliveries are possible. Deleting it would let two old events start another shipment.
These flags work because each fact holds for the rest of the process. If a reservation can
expire, model that transition and decide how to handle a late payment or compensate for
work already done.

## Persist progress and deliver the next step

1. With `UltraBundle`, register the [schema and mapped table](../../src/MessageHandling/Tests/Stateful/Example/Shipment/ShipmentSchema.php),
   state, handler and three `#[Event]` classes for autoconfiguration. Follow the
   [StateStore setup](../stored-state/symfony.md) and [unit-of-work wiring](../transactions/symfony.md).
   The example events have no `#[DomainIdentifier]`, so the [decision publishes](stateful.md#event-publication-and-commit)
   `OrderReadyToShip` on the bus and persists progress in the table. No event store is required.
2. Subscribe to `OrderReadyToShip` for the next step. To issue a command, call
   `MediatorInterface::send()` from that subscriber. Returning a command from a decision
   does not dispatch it.
3. For an external shipping service, make that subscriber `#[Asynchronous]`. Configure the
   [transactional outbox](async.md#outbox-and-external-effects) on the same connection and
   unit of work as the progress update so both commit together. Synchronous subscribers can
   run before commit. Give the shipping service a stable idempotency key such as the shipment
   ID in case the worker retries after a successful call.

If two handlers both see a missing row, the [optimistic expectations](stateful.md#consistency-responsibilities)
allow only one insert to commit. Retry the failed operation in a new unit-of-work scope so it
can decide again using the committed row. The [queue retry policy](async.md#retries-and-dead-letters)
applies to queued deliveries. The caller owns retries for synchronous work.

## Run the example

After [setup](../development.md#setup), run the [saga tests](../../src/MessageHandling/Tests/Stateful/SagaTest.php)
with the compiled bus, in-memory storage and queue worker.

```sh
bin/phpunit src/MessageHandling/Tests/Stateful/SagaTest.php
```

The tests interleave two orders, repeat events, race two first deliveries and roll back a
completed decision after flush. Only the successful retry leaves work for the shipping subscriber.

For progress already recorded in event history, the Faculty example takes another route.
An [event subscriber](../../examples/faculty/src/Faculty/Automation/AllCoursesFullyBookedNotifier/WhenCourseAvailabilityChangesThenMaybeSendNotification.php)
sends a [decision command](../../examples/faculty/src/Faculty/Write/SendAllCoursesFullyBookedNotificationCommand.php)
that reconstructs course availability and whether the faculty has already been notified.
