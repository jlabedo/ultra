# Sagas

An order can ship once payment has cleared and stock is reserved. Either event can arrive
first. A [saga](../../GLOSSARY.md) remembers the first fact. If stock arrives first, it also
requests a check in 30 minutes to expire an unpaid reservation.

Put `#[EventHandler]` and `#[DecisionHandler]` on the same method. The first subscribes it to
the event bus. The second loads the decision state and applies the returned effects, even
though `EventBusInterface::publish()` returns `void`. Once both facts are known the saga
returns the completed progress and a [`Send` effect](stateful.md#commands-as-decision-effects)
to request shipment.

## Identify one shipment

The [shipment example](../../src/MessageHandling/Tests/Stateful/Example/Shipment) assumes one
reservation and one shipment per order. Its [stored state](../stored-state/mapping.md)
records payment, reservation and whether the reservation expired.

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
        public bool $expired = false,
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
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\EventHandler;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\StatefulMessageHandling\Send;
use Ultra\Time\Duration;

final class ShipmentSaga
{
    #[EventHandler]
    #[DecisionHandler]
    public function onPaymentReceived(
        PaymentReceived $event,
        #[BindTo('orderReference')]
        ?ShipmentProgress $progress,
    ): array {
        if ($progress?->paid || $progress?->expired) {
            return [];
        }

        $next = new ShipmentProgress(
            $event->orderReference,
            paid: true,
            stockReserved: $progress?->stockReserved ?? false,
        );

        return $next->stockReserved ? [$next, new Send(new ShipOrder($next->orderId))] : [$next];
    }

    #[EventHandler]
    #[DecisionHandler]
    public function onStockReserved(StockReserved $event, ?ShipmentProgress $progress): array
    {
        if ($progress?->stockReserved || $progress?->expired) {
            return [];
        }

        $next = new ShipmentProgress($event->orderId, paid: $progress?->paid ?? false, stockReserved: true);

        return [
            $next,
            $next->paid
                ? new Send(new ShipOrder($next->orderId))
                : new Send(
                    new ExpireReservation($next->orderId),
                    AsyncDispatch::delayedBy(Duration::minutes(30))->asContext(),
                ),
        ];
    }

    #[Handles]
    #[Asynchronous('shipment.expire-reservation')]
    #[DecisionHandler]
    public function expire(ExpireReservation $command, ShipmentProgress $progress): ?ShipmentProgress
    {
        if ($progress->paid || !$progress->stockReserved) {
            return null;
        }

        return new ShipmentProgress($command->orderId, paid: false, stockReserved: false, expired: true);
    }
}
```

| Publication | Progress after commit | Command queued |
| --- | --- | --- |
| `$bus->publish(new PaymentReceived('a'))` | Order A paid | None |
| `$bus->publish(new StockReserved('b'))` | Order B reserved | `ExpireReservation('b')` after 30 minutes |
| `$bus->publish(new StockReserved('a'))` | Order A paid and reserved | `ShipOrder('a')` |
| `$bus->publish(new StockReserved('a'))` | Unchanged | None |
| `$bus->publish(new PaymentReceived('b'))` | Order B paid and reserved | `ShipOrder('b')` |

## Check the reservation at delivery

The first reservation for an unpaid order [schedules a check](async.md#schedule-a-command).
Repeated reservations leave the original deadline in place. The command carries the order ID
so the worker can load the latest progress when it runs `expire()`.

- In the sequence above, B's payment commits before the check. The worker acknowledges the
  pending command without changing progress or requesting a second shipment.
- If B is still unpaid, the check marks the reservation expired. Late payments and repeated
  reservations cannot reopen it. Keep the terminal row while late deliveries are possible.

The queue makes the check eligible after 30 minutes. A payment can still win if the worker
runs late. For a strict cutoff, persist the deadline and check it in the payment decision too.
This example records expiry in the saga. Releasing physical inventory and refunding a late
payment require their own business decisions. If an order can be reserved again, include a
reservation ID so an old check cannot expire the new reservation.

## Persist progress and deliver the next step

1. With `UltraBundle`, register the [schema and mapped table](../../src/MessageHandling/Tests/Stateful/Example/Shipment/ShipmentSchema.php),
   state, saga and two incoming `#[Event]` classes for autoconfiguration. Follow the
   [StateStore setup](../stored-state/symfony.md) and [unit-of-work wiring](../transactions/symfony.md).
   The progress table holds the entire decision state. This example needs no event store.
2. Register [`ShipOrder`](../../src/MessageHandling/Tests/Stateful/Example/Shipment/ShipOrder.php)
   and its asynchronous handler, plus [`ExpireReservation`](../../src/MessageHandling/Tests/Stateful/Example/Shipment/ExpireReservation.php).
   The saga handles the latter itself. Both commands declare a [stable message type](async.md#persistent-message-types)
   and use `#[Normalizable]` so
   [Mapper](../mapping/README.md) can precompile the normalizers used by the PostgreSQL queue.
3. Configure the [transactional outbox](async.md#outbox-and-external-effects) on the same
   connection and unit of work as the progress update so both commit together. A completed
   row means shipment was requested. The worker may still need to contact the shipping service.
   Use the order ID as an idempotency key for this single shipment in case the worker retries
   after a successful call.

If two handlers both see a missing row, the [optimistic expectations](stateful.md#consistency-responsibilities)
allow only one insert to commit. Retry the failed operation in a new unit-of-work scope so it
can decide again using the committed row. The [queue retry policy](async.md#retries-and-dead-letters)
applies to queued deliveries. The caller owns retries for synchronous work.

## Run the example

After [setup](../development.md#setup), start with the [isolated decisions](decisions.md#test-a-decision-in-isolation)
to check the returned progress, shipment command and expiry schedule. Then run the
[saga tests](../../src/MessageHandling/Tests/Stateful/SagaTest.php) with the compiled bus,
in-memory storage and queue worker. The [integration guide](decision-scenarios.md#resume-a-shipment)
shows how to test payment and expiry with `DecisionScenario`.

```sh
bin/phpunit src/MessageHandling/Tests/Stateful/IsolatedDecisionTest.php
bin/phpunit src/MessageHandling/Tests/Stateful/SagaTest.php
```

The integration tests interleave two orders, repeat events and race two first deliveries. They advance a
controlled clock to check expiry and obsolete deadlines, and roll back after flush to verify
that neither a shipment nor an expiry command survives a failed decision.

For progress already recorded in event history, the Faculty example takes another route.
An [event subscriber](../../examples/faculty/src/Faculty/Automation/AllCoursesFullyBookedNotifier/WhenCourseAvailabilityChangesThenMaybeSendNotification.php)
sends a [decision command](../../examples/faculty/src/Faculty/Write/SendAllCoursesFullyBookedNotificationCommand.php)
that reconstructs course availability and whether the faculty has already been notified.
