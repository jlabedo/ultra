# Stateful message handling

Read this contract when changing decision effects or state injection. See [bindings and examples](decisions.md) for configuration.

## Two persistence approaches

Use `#[Decision]` alone on a command method, a separate command handler or an event subscriber.
See [handler declarations](README.md#declaring-handlers) for routing and [sagas](sagas.md)
for a decision that resumes from persisted progress each time a related event arrives.

Event-sourced state and stored state are peer approaches. Neither requires a state to represent a complete domain entity or an aggregate root. See the [glossary](../../GLOSSARY.md) and the [architectural rationale](../adr/0001-decision-specific-states.md).

Install `ultra/state-store` for stored-state decisions and readers. Event-sourced decisions
can run without StoredState or a unit of work.

The signature can declare event-sourced states, stored states, or neither. An event-sourced state is reconstructed from relevant events, even when no events match. A missing stored state is represented by null when the parameter allows it, or causes a `StateNotFoundException` otherwise. The aspect applies returned effects independently of which states it loads.

## Consistency responsibilities

For `#[Decision]`, the signature identifies injected states whose reads receive automatic optimistic concurrency protection. Each event-sourced loading round contributes one append condition from its final page.
Ultra checks these conditions with the event batch. When there are no events to append,
Ultra still checks them for stored-state saves and deletions, [personal data effects](#personal-data-effects)
and [returned commands](#commands-as-decision-effects). A shared unit of work checks them at
flush and rolls back all writes in the same transaction on conflict. A direct event store checks
them before applying these effects. Use a shared transaction for atomicity across stores.

Stored-state decisions register expectations for loaded or missing states, including states that are not subsequently saved.

If a decision can observe a missing state without creating it, set
[`protectAbsentKeys: true`](../stored-state/mapped-table.md#protecting-absent-keys) on the table's `OptimisticRowMapping`.

Use `#[StateReader]` on a `#[Handles]` method to read event-sourced states, stored states, or both.
The reader uses the same [identifier bindings](decisions.md#dependent-states) as a decision.
In each loading round, all event-sourced states [share one paginated query](../event-sourcing/states.md#replay-across-pages).
The reader discards the append conditions, registers no stored-state expectations and returns
the handler result directly. Enroll those dependencies explicitly when a reader participates in a decision.

For example, a query can bind `courseId` to the `course` tag without installing a stored-state backend.

```php
#[Query]
final readonly class IsCourseFull
{
    public function __construct(public string $courseId) {}

    #[Handles]
    #[StateReader]
    public function read(CourseCapacityState $course): bool
    {
        return $course->isFull();
    }
}
```

This is only part of a decision's consistency boundary. The caller is responsible for additional dependencies, including reads performed by services and queries that need explicit expectations or query guards. Use [row observations](../stored-state/README.md#reads-and-observations) or [query guards](../stored-state/query-guards.md) for those dependencies.

## Deleting stored states

Return [`Delete`](../../src/MessageHandling/Stateful/Delete.php) alone or in a flat array with other effects.

```php
use Ultra\StatefulMessageHandling\Delete;

#[Decision]
public function decide(ReservationState $reservation): array
{
    $reservation->ensureCanBeCancelled();

    return [new Delete($reservation), new ReservationCancelled($this->reservationId)];
}
```

When the decision only needs to ensure absence, return
[`DeleteIfPresent`](../../src/MessageHandling/Stateful/DeleteIfPresent.php) by identity.
This avoids loading the state and its collections.

```php
use Ultra\StatefulMessageHandling\DeleteIfPresent;

#[Decision]
public function decide(): DeleteIfPresent
{
    return new DeleteIfPresent(ReservationState::class, $this->reservationId);
}
```

Pass `scope` as the third argument for a scoped state. A missing root at flush is acceptable
unless an earlier operation required its presence. Both effects preserve all expectations
registered by injected states. A companion event is dispatched even if no row matches,
so only return it when its meaning is independent of whether a row was removed.

The aspect buffers saves and deletions in return order. A deletion supersedes an earlier save.
Saving the same row after deletion raises `ConcurrencyException` until flush or clear.
Synchronous handlers already see the row as absent. The caller receives the original result.

The injected state keeps its optimistic read protection. Wrapping another instance adds no
read expectations. Its mapped identity and declared collections determine
[what gets deleted](../stored-state/README.md#deletion). An unmapped target raises
`UnknownStateException`. For event-sourced state, return a domain event describing the change.

## Commands as decision effects

Return a `#[Command]` object to dispatch it through `MediatorInterface::send()`.
Return it alone or in a flat array with states, events and other commands.

```php
return [$progress, new ShipOrder($progress->orderId)];
```

The compiler discovers commands and queries from registered classes and handler signatures.
Register the message class explicitly if it has no local handler. An unregistered object
has no command effect. A registered command without a route fails at dispatch.
Returning a registered query, even inside [`Send`](../../src/MessageHandling/Stateful/Send.php),
raises `LogicException` before dispatch.

Each occurrence triggers one send. The caller receives the original decision result.
A child decision applies its own effects. Its return value
does not replace the parent's result.

Each command gets a [child context](README.md#handler-metadata) from the final decision context,
including changes from inner advice. Only propagated entries are inherited. To add or
override values for one command, pass an array or a `MessageContext` as you would with the
mediator. Other effects keep their own contexts.

```php
use Ultra\StatefulMessageHandling\Send;

return new Send(new ShipOrder($orderId), context: ['locale' => 'fr']);
```

`Send` converts arrays to an immutable `MessageContext` at construction. The default
propagator assigns a fresh message ID and records the decision message as the cause,
even if the supplied context contains those IDs. Unless overridden, the child inherits
the parent's correlation ID and gets the current time as its occurrence time. Local
entries supplied on the effect are available during that command's dispatch.

The command follows its usual route. A synchronous handler joins the active
[unit of work](../transactions/README.md#unitofwork). An asynchronous handler queues
the command using the [configured sender](async.md#outbox-and-external-effects).
Sending requires a mediator. A decision without state dependencies can return a command without
an event registry, event bus or store.

When a decision returns commands directly or through `Send` without appending events, its
event-sourced reads still guard the dispatch. With a shared unit of work, Ultra checks
those conditions at flush together with any child writes, even if the only pending
effect is an enqueue. A conflict prevents the buffered command from reaching the queue.
The worker makes a separate decision and must read any facts it needs at delivery.

With a direct event store, Ultra checks the conditions before dispatch. Each synchronous
child decision also checks them alongside its own conditions when it appends events or
delegates again. Use a shared unit of work and transaction for atomicity across commands.
Otherwise an earlier command can commit a change that invalidates a later one.

The [shipment saga](sagas.md#check-the-reservation-at-delivery) uses the same argument
to [schedule a command](async.md#schedule-a-command) when stock is reserved before payment.

```php
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\Time\Duration;

return new Send(
    new ExpireReservation($orderId),
    AsyncDispatch::delayedBy(Duration::minutes(30))->asContext(),
);
```

The queue applies the delay for an asynchronous handler. A synchronous handler
still runs immediately.

## Personal data effects

Return [`Record` or `Erase`](../personal-data/README.md#return-personal-data-effects) from a
decision that needs erasable data. Both effects require the optional `PersonalData` participant
in the [same unit of work and transaction](../personal-data/README.md#assembly-and-transactions)
as the other writes. The [delivery example](../../examples/personal-data/decisions.php)
uses a single address version for an event and a stored state.

```php
use Ultra\PersonalData\Record;
use Ultra\PersonalData\Subject;

$address = new Record(new Subject('customer', $customerId), 'address', $value);
return [
    $address,
    new DeliveryState($customerId, $address->reference),
    new DestinationChanged($customerId, $address->reference),
];
```

The aspect buffers personal effects in their relative return order before saving states,
appending events or dispatching commands. Recording then erasing the same category leaves
an erased reference. Reversing the order raises `SubjectErased`. A synchronous handler can
resolve the buffered data even if its command comes first. Personal effects stay local to the
decision. Only the returned events and commands go to their respective buses.

## Event publication and commit

A decision can update a mapped state and emit an event together.

```php
return [
    $company->withMonthlyMinutes($this->monthlyMinutes),
    new CompanyPlanChanged($this->companyId, $this->monthlyMinutes),
];
```

The event registry (provided by `ultra/events`) recognizes returned events and uses the identifiers
compiled from `#[DomainIdentifier]` properties. Events with at least one such property are appended
to the event store and published on the bus. Events without any are published on the bus only.
An invalid declared identifier value fails the decision before append or publication. See the
[domain identifier contract](../event-sourcing/event-store.md#domain-identifier-values).

The aspect prepares all returned effects before dispatch. It buffers personal data, then state saves and deletions, then
appends events with domain identifiers in a single batch in return order. Finally it publishes
registered events and sends commands in their combined return order. For example, given
`[$command, $event, $state]`, a synchronous command handler runs before the
event's subscribers and can already read the entire appended batch and buffered states.
For an asynchronous handler this ordering applies to the enqueue. The worker executes
the handler separately.

If a returned effect requires a missing state store, mediator, event bus, event store, normalizer or PersonalData participant, the
aspect throws a `LogicException` before applying the effects. A routing or handler failure
propagates and stops subsequent dispatches. Use a shared [transaction](../transactions/README.md)
to roll back participating writes and enqueues. Synchronous external calls cannot be undone.

The stored metadata and bus delivery share the same child context. For each event, Ultra
takes the occurrence time from
the DTO property marked `#[Ultra\Events\Attribute\OccurredAt]` when declared,
or uses the [child context occurrence time](README.md#handler-metadata).
Mark at most one instance property, typed as non-nullable `DateTimeImmutable` or a subclass.
The registry supports public, protected and private properties.
Handlers receive it in `MessageContextKeys::OCCURRED_AT` as an ISO 8601 string with
microseconds and UTC offset. The stored event exposes the same instant in `Event::occurredAt`.
Synchronous subscribers can read buffered changes in the same unit of work
before flush and commit.

Returning events for persistence requires an event store and a normalizer. Publication requires an event bus.
A decision that neither appends events nor returns a command does not check event-sourced reads.

For handlers producing external effects, follow the [asynchronous delivery and outbox contract](async.md#outbox-and-external-effects).

## Mixed decisions

Handlers can involve both event-sourced states and stored states. This capability still has limitations: derived state identifiers can depend only on states of the same persistence family, because each persistence family loads its states independently. Broader guarantees for mixed decisions are a desired future direction, rather than an established current contract.

## Flush, conflicts and retries

For flush ordering, transaction boundaries and nested work, use the [transaction contract](../transactions/README.md).

A concurrency conflict is distinct from a business invariant violation. Retry policy currently belongs to the caller; a framework retry module is planned in [TODO](../../TODO.md).

## Code references

- [DecisionAspect](../../src/MessageHandling/Stateful/DecisionAspect.php)
- [EventSourcedDecisionStates](../../src/MessageHandling/Stateful/EventSourcedDecisionStates.php)
- [StoredStates](../../src/MessageHandling/Stateful/StoredStates.php)
- [StateReaderAspect](../../src/MessageHandling/Stateful/StateReaderAspect.php)
- [EventStoreUnitOfWork](../../src/EventSourcing/EventStore/EventStoreUnitOfWork.php)
- [AsyncQueueUnitOfWork](../../src/MessageHandling/Runtime/Async/AsyncQueueUnitOfWork.php)
- [PostgresAsyncQueue](../../src/MessageHandling/PostgresQueue/PostgresAsyncQueue.php)

## Test ownership and maintenance

The guarantee suites live in `src/MessageHandling/Tests/Stateful`; persistence primitives remain owned by
[Event sourcing](../event-sourcing/README.md#test-ownership) and
[StateStore](../stored-state/README.md#test-ownership-and-maintenance).

| Guarantee | Suite |
| --- | --- |
| Self and separate handlers receive the requested state, including nested and composite identities, multi-tag event-sourced states and nullable stored states and read-only handlers; independent compilations retain their own services and states after generated-file cleanup | [StateInjectionTest](../../src/MessageHandling/Tests/Stateful/StateInjectionTest.php) |
| Independent and dependent states load in the right rounds, observe prior decisions and propagate missing source states | [DependentStateLoadingTest](../../src/MessageHandling/Tests/Stateful/DependentStateLoadingTest.php) |
| Ambiguous, missing, cyclic or incompatible bindings fail during compilation | [BindingDeclarationTest](../../src/MessageHandling/Tests/Stateful/BindingDeclarationTest.php) |
| Loaded dependencies guard append or flush, even when they produce no returned save | [ReadConsistencyTest](../../src/MessageHandling/Tests/Stateful/ReadConsistencyTest.php) |
| Invariant violations preserve the violation list, message and cause | [InvariantViolationTest](../../src/MessageHandling/Tests/Stateful/InvariantViolationTest.php) |
| [Isolated decisions](decisions.md#test-a-decision-in-isolation) compare ordered return values and distinguish no effects from invariant violations | [IsolatedDecisionTest](../../src/MessageHandling/Tests/Stateful/IsolatedDecisionTest.php) |
| [Integration scenarios](decision-scenarios.md) seed history, dispatch through the mediator and inspect persisted events and state after success or rejection | [DecisionScenarioTest](../../src/MessageHandling/Tests/Stateful/DecisionScenarioTest.php) |
| Decisions prepare personal data, state and events before dispatching effects in order. Sends preserve the parent result and isolate context overrides and schedules per command | [DecisionEffectsTest](../../src/MessageHandling/Tests/Stateful/DecisionEffectsTest.php) |
| Decisions publish registered events once after preparing states and any append, and share the child context with stored metadata where applicable | [EventPublicationTest](../../src/MessageHandling/Tests/Stateful/EventPublicationTest.php) |
| A saga resumes by business ID, rechecks pending reservations at delivery, detects competing inserts and rolls back progress and queued commands together | [SagaTest](../../src/MessageHandling/Tests/Stateful/SagaTest.php) |
| Dumped Symfony containers assemble each available persistence family and apply effects independently of the handler's state parameters | [ContainerAssemblyTest](../../src/MessageHandling/Tests/Stateful/ContainerAssemblyTest.php) |

Providers express alternative persistence families, binding forms or result shapes. Shared support assembles
real extensions and cleans generated files; assertions remain in the suites. Cases run in PHPUnit's main
process. Each compilation owns a directory and a logical Mapper generation namespace; dumped containers
also have distinct class names. Applications have independent buffers and services. The saga
conflict test shares one backing database between two applications.
The coexistence cases compile the same fixtures twice, remove the first application's generated files and
verify that both applications remain usable with independent state.

`SagaTest` uses the compiled event bus and queue worker. `EventPublicationTest` uses an instrumented
`EventBusInterface` to observe publication ordering and context propagation. Routing guarantees
belong to [MessageHandling](README.md#guarantee-suites).

Use the shared [test-refactoring rules](../development.md#refactoring-tests) to maintain these guarantees
and compare coverage and mutations.
