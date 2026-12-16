# Decision integration tests

Use [`DecisionScenario`](../../src/MessageHandling/Stateful/Testing/DecisionScenario.php)
to exercise the application's compiled mediator, event bus and unit of work from PHPUnit.
It lets a test prepare stored state or event history, dispatch one message and inspect
the result in the application's stores. For the values a single handler returns before
Ultra applies them, use an [isolated decision test](decisions.md#test-a-decision-in-isolation).

## Set up the test application

The helper ships with `ultra/ultra` and `ultra/stateful-message-handling`. Install PHPUnit
as a development dependency. Register the helper in the **test container** alongside
the application's handlers, buses and [unit of work](../transactions/symfony.md).
In Symfony, add the following definition to `config/services_test.yaml`.

```yaml
services:
    Ultra\StatefulMessageHandling\Testing\DecisionScenario:
        autowire: true
        public: true
```

In a kernel test, retrieve it with
`$scenario = static::getContainer()->get(DecisionScenario::class)` after importing
`Ultra\StatefulMessageHandling\Testing\DecisionScenario`. With a standalone
`ContainerBuilder`, register the class with `setAutowired(true)->setPublic(true)`.

Use dedicated test stores and replace external clients with test doubles. Handlers,
subscribers and their dependencies really run. The scenario uses the current container
and leaves its data in place between steps. For isolation between tests, see
[in-memory test sessions](../testing/in-memory.md).

## Resume a shipment

In the [shipment saga](sagas.md), the payment handler binds an order reference to stored
progress. Seed the row, publish a payment and verify the resulting shipment request.

```php
$scenario
    ->givenStates(new ShipmentProgress('a', paid: false, stockReserved: true))
    ->whenPublished(new PaymentReceived('a'))
    ->thenState('a', new ShipmentProgress('a', paid: true, stockReserved: true))
    ->thenQueued(new ShipOrder('a'));

$scenario->whenPublished(new PaymentReceived('a'))->thenQueued();
$scenario->whenDrained()->thenReturned(1);
```

The second payment adds no messages. The first request remains queued until the worker
runs. `givenStates(...)` saves the supplied objects through [StateStore](../stored-state/README.md)
in one work scope. It runs no decision, so it also skips any scheduling that the original
reservation would have triggered.

To exercise the deadline itself, publish the reservation in a fresh scenario. Register a
shared [`StatickClock`](../../src/Time/Runtime/StatickClock.php) as `Ultra\Time\ClockInterface`
for the scenario and queue.

```php
use Ultra\Time\Duration;

$scenario->whenPublished(new StockReserved('b'))->thenQueued(new ExpireReservation('b'));
$scenario->whenDrained(after: Duration::minutes(29))->thenReturned(0);
$scenario->whenDrained(after: Duration::minutes(1))
    ->thenReturned(1)
    ->thenState('b', new ShipmentProgress('b', paid: false, stockReserved: false, expired: true));
```

`whenDrained()` drains all eligible deliveries, including earlier work. The
[worker](async.md#consume-a-queue) owns a separate work scope for each delivery.
Passing `after` advances the shared clock before draining. It rejects negative durations
and clocks other than `StatickClock` to avoid real waits.

## Replay course history

Use `givenEvents(...)` with registered event objects carrying domain identifiers. The
scenario uses the application's registry and mapper to append a batch directly to the
[event store](../event-sourcing/event-store.md). This prepares history without publishing
the events. The next command loads its states through the normal compiled bindings.

```php
$command = new SubscribeStudentToCourseCommand('c', 's');

$scenario
    ->givenEvents(new CourseCreated('c', 'Math', 1))
    ->whenSent($command)
    ->thenAppended(new StudentSubscribed('c', 's'));

$scenario->whenSent($command)
    ->thenViolates('course.full', 'student.already_subscribed')
    ->thenAppended();
```

## What a step observes

`whenSent($command, $context)` and `whenPublished($event, $context)` accept the same
optional array or `MessageContext` as the buses. Each wraps the dispatch and its
synchronous children in a single `UnitOfWork::run()`. Start each step outside active work
with no pending changes. An enclosing transaction, if present, still belongs to the caller.

Chain [assertions](../../src/MessageHandling/Stateful/Testing/DecisionStep.php) on the
returned step. Assertions never repeat the action.

| Assertion | Observation |
| --- | --- |
| `thenReturned($value)` | The mediator's original return value, `null` for publication or the worker's delivery count. |
| `thenViolates(...$codes)` | All codes of a thrown `InvariantViolation`, in order. Assert this first to inspect effects after rejection. Other exceptions propagate. |
| `thenState($id, $expected)` | Loads the expected object's class by ID from the current state store. Check it before advancing to another step. |
| `thenMissing($class, $id)` | Checks that the current state store has no row for this identity. |
| `thenAppended(...$events)` | New stored events in append order, rehydrated as domain objects. Publication-only events are excluded. |
| `thenQueued(...$messages)` | New message payloads still pending on the injected `InMemoryQueue` at the end of the step, in enqueue order. Includes delayed messages. |

Use `thenAppended()` or `thenQueued()` with no arguments to expect an empty sequence.
Both sequences are captured per step, including work from synchronous child handlers.
The history comparison reads the whole test journal to establish a checkpoint. Queue
inspection compares [pending message IDs](async.md#inspect-an-in-memory-queue) without
reserving deliveries. Use small, isolated stores so unrelated writers cannot contribute
to either sequence. An assertion that needs an unconfigured store or queue fails explicitly.

See [SagaTest](../../src/MessageHandling/Tests/Stateful/SagaTest.php) and
[DecisionScenarioTest](../../src/MessageHandling/Tests/Stateful/DecisionScenarioTest.php)
for executable scenarios and container setup.
