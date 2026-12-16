# Stateful message handling

Read this contract when changing decision effects, state injection or CHECK. See [bindings and examples](decisions.md) for configuration.

## Two persistence approaches

Use `#[DecisionHandler]` on a self-handling message (`#[SelfHandler]`), a separate mediator
handler (`#[Handles]`) or an event subscriber (`#[EventHandler]`). See [sagas](sagas.md)
for a decision that resumes from persisted progress each time a related event arrives.

Event-sourced state and stored state are peer approaches. Neither requires a state to represent a complete domain entity or an aggregate root. See the [glossary](../../GLOSSARY.md) and the [architectural rationale](../adr/0001-decision-specific-states.md).

Install `ultra/state-store` for stored-state decisions and readers. Event-sourced decisions
can run without StoredState or a unit of work.

The signature can declare event-sourced states, stored states, or neither. An event-sourced state is reconstructed from relevant events, even when no events match. A missing stored state is represented by null when the parameter allows it, or causes a `StateNotFoundException` otherwise. The aspect applies returned effects independently of which states it loads.

## Consistency responsibilities

For `#[DecisionHandler]`, the signature identifies injected states whose reads receive automatic optimistic concurrency protection. The event batch, when there is one to append, is guarded by the append conditions from all event-sourced loading rounds. Stored-state decisions register expectations for loaded or missing states, including states that are not subsequently saved.

Enable [absence observations](../stored-state/mapped-table.md#table-policy) on tables whose missing states can
remain check-only in the flush plan. This includes nullable states that can be missing in CHECK mode.

`#[StateReader]` resolves bindings and loads stored states without registering the decision handler's optimistic expectations. Enroll those dependencies explicitly when a reader participates in a decision.

This is only part of a decision's consistency boundary. The caller is responsible for additional dependencies, including reads performed by services and queries that need explicit expectations or query guards. See [StateStore](../stored-state/README.md) for those mechanisms.

## Experimental CHECK mode

CHECK is an early proof of concept whose long-term usefulness and contract remain unresolved. Its current design should not be treated as a settled validation API.

The decision aspect loads states and executes the handler and its services. CHECK returns violations from an InvariantViolation, or an empty list on success. It skips returned state saves, event appends, publications and command sends. Other exceptions propagate. Stored-state expectations are registered before CHECK runs. Effects performed directly by the handler or its services are not prevented by this mode.

## Commands as decision effects

Return [`Send`](../../src/MessageHandling/Stateful/Send.php) from a `#[DecisionHandler]` to
dispatch a command through `MediatorInterface::send()`. Return it on its own or mix it with
states, events and other sends in a flat array.

```php
use Ultra\StatefulMessageHandling\Send;

return [$progress, new Send(new ShipOrder($progress->orderId))];
```

The aspect sends the wrapped command for each occurrence of `Send` it reaches. Returning a
bare command leaves it undispatched. The caller receives the original decision result,
including the `Send` objects. A child decision applies its own effects. Its return value
does not replace the parent's result. [CHECK](#experimental-check-mode) skips returned sends.

Each command gets a [child context](README.md#handler-metadata) from the final decision context,
including changes from inner advice. Only propagated entries are inherited. To add or
override values for one command, pass an array or a `MessageContext` as you would with the
mediator. Other effects keep their own contexts.

```php
return new Send(new ShipOrder($orderId), context: ['locale' => 'fr']);
```

`Send` converts arrays to an immutable `MessageContext` at construction. The default
propagator assigns a fresh message ID and records the decision message as the cause,
even if the supplied context contains those IDs. Unless overridden, the child inherits
the parent's correlation ID and gets the current time as its occurrence time. Local
entries supplied on the effect are available during that command's dispatch.

The command follows its usual route. A synchronous handler joins the active
[unit of work](../transactions/README.md#unitofwork). An `#[Asynchronous]` handler queues
the command using the [configured sender](async.md#outbox-and-external-effects).
Sending requires a mediator. A decision without state dependencies can return `Send` without
an event registry, event bus or store.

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

The queue applies the delay for an `#[Asynchronous]` handler. A synchronous handler
still runs immediately.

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

The aspect prepares all returned effects before dispatch. It buffers mapped states, then
appends events with domain identifiers in a single batch in return order. Finally it publishes
registered events and sends commands in their combined return order. For example, given
`[new Send($command), $event, $state]`, a synchronous command handler runs before the
event's subscribers and can already read the entire appended batch and buffered states.
For an asynchronous handler this ordering applies to the enqueue. The worker executes
the handler separately.

If a returned effect requires a missing mediator, event bus, event store or normalizer, the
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

Append requires an event store and a normalizer. Publication requires an event bus.
Without event-sourced state reads, the batch is appended without automatic append conditions.
Those conditions are checked only when there is a batch to append. Returning just a `Send`
does not check append conditions from the parent decision's event-sourced reads.

For handlers producing external effects, follow the [asynchronous delivery and outbox contract](async.md#outbox-and-external-effects).

## Mixed decisions

Handlers can involve both event-sourced states and stored states. This capability still has limitations: derived state identifiers can depend only on states of the same persistence family, because each persistence family loads its states independently. Broader guarantees for mixed decisions are a desired future direction, rather than an established current contract.

## Flush, conflicts and retries

For flush ordering, transaction boundaries and nested work, use the [transaction contract](../transactions/README.md).

A concurrency conflict is distinct from a business invariant violation. Retry policy currently belongs to the caller; a framework retry module is planned in [TODO](../../TODO.md).

## Code references

- [DecisionAspect](../../src/MessageHandling/Stateful/DecisionAspect.php)
- [EventSourcedDecisionStates](../../src/MessageHandling/Stateful/EventSourcedDecisionStates.php)
- [StoredDecisionStates](../../src/MessageHandling/Stateful/StoredDecisionStates.php)
- [StateStoreReadAspect](../../src/MessageHandling/Stateful/StateStoreReadAspect.php)
- [DecisionMode](../../src/MessageHandling/Stateful/DecisionMode.php)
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
| Loaded dependencies guard append or flush, even when they produce no returned save and during CHECK | [ReadConsistencyTest](../../src/MessageHandling/Tests/Stateful/ReadConsistencyTest.php) |
| CHECK executes the decision and services, preserves violations, propagates other exceptions and bypasses returned effects | [CheckModeTest](../../src/MessageHandling/Tests/Stateful/CheckModeTest.php) |
| [Isolated decisions](decisions.md#test-a-decision-in-isolation) compare ordered return values and distinguish no effects from invariant violations | [IsolatedDecisionTest](../../src/MessageHandling/Tests/Stateful/IsolatedDecisionTest.php) |
| [Integration scenarios](decision-scenarios.md) seed history, dispatch through the mediator and inspect persisted events and state after success or rejection | [DecisionScenarioTest](../../src/MessageHandling/Tests/Stateful/DecisionScenarioTest.php) |
| Decisions prepare state and events before dispatching effects in order. Sends preserve the parent result and isolate context overrides and schedules per command | [DecisionEffectsTest](../../src/MessageHandling/Tests/Stateful/DecisionEffectsTest.php) |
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
