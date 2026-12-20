# Decision bindings and examples

Use `#[Decision]` alone on a [command method, separate handler or event subscriber](README.md#declaring-handlers).
The [shipment saga](sagas.md) returns stored state and a [command to send](stateful.md#commands-as-decision-effects) together.
For each state parameter, identify the [message property or method](#multi-tag-states)
that supplies its ID. If that method needs another state, check the [loading rounds](#dependent-states).

The examples below use [event-sourced states](../event-sourcing/states.md).
For stored states, see [mapping](../stored-state/mapping.md) and the
[Terms of Use example](../../examples/terms-of-use-state-store/README.md).
Both paths share the [consistency contract](stateful.md#consistency-responsibilities).

## Identifier values

Event-sourced state bindings accept `string|\Stringable` identifiers from properties or methods,
including dependent methods. Values are converted before loading under the
[domain identifier contract](../event-sourcing/event-store.md#domain-identifier-values).
A [dependent method](#dependent-states) may also return `null` for a nullable state parameter.
Other value types fail with `LogicException` identifying the state parameter and actual type.

## Attributes

| Attribute | Target | Purpose |
|-----------|--------|---------|
| `#[Decision]` | Method | Routes the message and applies decision effects. |
| `#[StateReader]` | Method | Injects event-sourced and stored states into a `#[Handles]` method for reading. |
| `#[Command]` | Class | Identifies a command for the mediator and for returned effects. |
| `#[Query]` | Class | Identifies a query for a regular `#[Handles]` method. |
| `#[EventSourcedEntity(tags: ['course', 'student'])]` | Class | Declares the identity tags of an event-sourced state. Decisions and readers require at least one tag and bind one value per tag. Aliases reuse their target tag’s value; see [state matching and aliases](../event-sourcing/states.md). |
| `#[EventSourcingHandler]` | Method | Marks a public event replay handler on a state / entity. |
| `#[Event('type.name')]` | Class | Registers an event type by name. |
| `#[DomainIdentifier('name')]` | Property | Declares an identifier for event storage and query matching. See [decision effects](stateful.md#event-publication-and-commit). |
| `#[BindTo('property.path')]` | Parameter | Override convention: use this message property path for the state’s id. |
| `#[BindTo(method: 'name')]` | Parameter | Override convention: call this public message method for the state’s id. Its parameters are other states of the same handler, matched by name (see [Dependent states](#dependent-states)). |
| `#[BindTo('property.path', tag: 'course')]` / `#[BindTo(method: 'name', tag: 'student')]` | Parameter | Override one event-sourced identity tag. Repeat for different tags; tags without overrides keep their convention. |

## Core types

- **Delete** wraps a [stored state to delete](stateful.md#deleting-stored-states).
- **Send** wraps a command and optional context for [dispatch as a decision effect](stateful.md#commands-as-decision-effects).
- **Violation** – `code` + `message` for invariant failures.
- **InvariantViolation** – Exception carrying `list<Violation>`, thrown by decision handlers when a rule is broken.
- **EventSourcedEntityLoader** – Pre-compiled loader that builds the typed query for an entity and rehydrates it from a shared batch of loaded `Ultra\EventStore\Event` values.

## Usage

### Running a command

The [course creation command](../../src/MessageHandling/Tests/Stateful/Example/Command/CreateCourseCommand.php)
binds `CourseCapacityState` through the command’s `courseId`. On `$mediator->send($command)`,
the aspect reconstructs the state even for an empty stream. The handler checks
`$course->exists()` and returns a `CourseCreated` event for a new course.
The mediator returns the original decision result.
For mixed results, check [personal data buffering](stateful.md#personal-data-effects) and
[effect ordering](stateful.md#event-publication-and-commit) for append, publication and command dispatch.

### Stored state scope

For a [scoped state](../stored-state/README.md#scoped-states), decisions and
`#[StateReader]` handlers bind both the ID and every scope property by name.
For example, a command with `productId` and `organizationId` can declare
`decide(Product $product)` directly. Missing or ambiguous sources fail compilation.
A row belonging to a different organization produces `null` for a nullable parameter
and `StateNotFoundException` for a required one. A failed required lookup leaves
no absence expectation for that row.

For a decision, the State Store prepares optimistic checks from the values read
from storage and the membership of each collection. It registers the checks in
parameter order as each stored argument passes validation. A nullable miss protects
absence. A required miss leaves earlier checks in place and skips later arguments
in that round, even when their rows arrived in the same SQL result. A buffered
increment protects the original stored value. A `#[StateReader]` registers no checks.

An unqualified `#[BindTo]` still targets the stored ID. Use the scope property
name in `tag` to override a scope binding, for example
`#[BindTo('actor.organizationId', tag: 'organizationId')]`.
All dependencies participate in the same loading rounds.

Event-sourced [scope tags](../event-sourcing/states.md#scope-tags) use the
same message conventions as other event-sourced tags.

### Multi-tag states

Each event-sourced tag has its own binding. For a state declaring `tags: ['course', 'student']`,
each tag resolves independently by convention: properties `courseId` or `course` for the first tag,
properties `studentId` or `student` for the second, or public instance methods `courseId()` and
`studentId()`. Bare tag names apply only to properties; a `course()` method is not a conventional source.

Exactly one candidate must exist per tag. Declaring both `course` and `courseId`, or either property
alongside `courseId()`, fails during compilation, even if they would return equal values. The error
lists the competing sources. `#[BindTo]` selects explicitly and bypasses conventional ambiguity for
that tag. Stored states continue to use their `#[StateId]` property name as their convention.

Use a tag-specific override when the message exposes a different property path or method:

```php
#[Decision]
public function decide(
    #[BindTo('reference.courseId', tag: 'course')]
    #[BindTo(method: 'selectedStudent', tag: 'student')]
    CourseStudentActivityState $activity,
): array {
    // return events
}
```

`BindTo` requires `tag` for a multi-tag state; single-tag event-sourced states and stored states
continue to accept an override without it. Unknown tags, alias names used as identity tags, and
duplicate overrides for the same tag fail during compilation. Each resolved event-sourced value
must be `string|\Stringable`; invalid values identify the state parameter and tag in the error.

The state’s [matching groups](../event-sourcing/states.md#matching-event-tags) determine whether events
match individual tags or a combination. Binding multiple tags does not change those groups. The aspect
passes all identifiers to both query construction and hydration; the resulting query, including alias
branches, participates in optimistic concurrency protection.

### Dependent states

A state’s id, or any individual event-sourced tag value, can depend on another loaded state: compute it with a public method of the message whose parameters are
other state parameters of the same handler, **matched by name** and typed with the same state class. The method is
found by convention (a method with the conventional id name, such as `companyMonthId()` for the `companyMonth` tag, provided neither conventional property exists) or
named with `#[BindTo(method: 'name')]` (add `tag` for a multi-tag state). A state loads only after
all dependencies from all of its tag bindings are available; a cycle through any tag fails compilation.

```php
#[Command]
final readonly class BookRoom
{
    public function __construct(public string $memberId, public Slot $slot) {}

    public function companyMonthId(MemberState $member): ?string
    {
        return null === $member->companyId ? null : $member->companyId.'@'.$this->slot->month();
    }

    #[Decision]
    public function decide(
        MemberState $member,
        ?CompanyMonthUsageState $usage, // companyMonth tag: bound to companyMonthId() by convention
    ): RoomBooked { /* ... */ }
}
```

- A method without parameters is a derived id (e.g. a normalized email), computed from the message alone.
- Dependencies are resolved when the container is compiled into loading rounds: first the states bound to
  properties or parameterless methods, then the states whose sources are all loaded. An unknown parameter name, a
  parameter that is not a state of the same flavor, a type mismatch, or a cycle fails the compilation. For a
  separate `#[Decision]` handler, the method belongs to the message class, not to the handler.
- For members without a company, `companyMonthId()` returns `null`. Ultra skips the load and passes `null` for
  `$usage`. For a multi-tag state, one missing dependent tag skips the entire state. A valid ID with no matching
  events still gives the initial state. Properties and parameterless methods must always supply a valid ID.
- Any state depending on a nullable state must itself be nullable. When the source is `null`, Ultra skips the
  dependent ID method and passes `null` for that state too.
- Each nonempty event-sourced round uses one combined query and [replays all pages](../event-sourcing/states.md#replay-across-pages).
  The final checkpoint of **each** round guards a decision's append, so a concurrent change
  to a source stream (the member moved company) makes the append fail.
- Independent stored roots in a round share a read by state class and scope. On a shared
  PostgreSQL session these groups and the first event page can use one [pipeline](../postgres/session.md#batching-store-reads).
  The handler receives hydrated arguments in signature order after all rounds finish.
- State-store states: when a source state is missing (`null`), the dependent state is `null` too, without being
  loaded or expected. Every loaded state is
  expected, and the expectation is checked at flush even if the state is not saved, so a concurrent change to a
  source row (the member moved company) makes the flush fail.
- `#[StateReader]` uses the same binding and dependency rules for both kinds of state. See [reader consistency responsibilities](stateful.md#consistency-responsibilities).
- A method bound by convention adds a loading round without any attribute on the parameter: read the message's id
  methods to see a handler's dependencies.
- Limitation: a method can only depend on states of the same flavor. An event-sourced state cannot feed a state-store
  id, or the reverse, because the compiler resolves identifiers separately for each kind of state.

### Stream Existence

Model existence on event-sourced state, as in [CourseCapacityState](../../src/EventSourcing/Tests/State/Example/State/CourseCapacityState.php).
For stored states, [parameter nullability](stateful.md#two-persistence-approaches) controls missing-row behavior.

## Test a decision in isolation

Use [`Decision`](../../src/MessageHandling/Stateful/Testing/Decision.php) in a PHPUnit test
to check what a single handler returns. It ships with `ultra/ultra` and
`ultra/stateful-message-handling`. Install `phpunit/phpunit` as a development dependency.

For example, the [shipment saga](sagas.md) schedules a check when stock arrives before payment.
Pass `null` for the missing progress and compare the entire decision, including the delay.

```php
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StatefulMessageHandling\Testing\Decision;
use Ultra\Time\Duration;

$saga = new ShipmentSaga();

Decision::given(null)
    ->when($saga->onStockReserved(...), new StockReserved('a'))
    ->then(
        new ShipmentProgress('a', paid: false, stockReserved: true),
        new Send(new ExpireReservation('a'), AsyncDispatch::delayedBy(Duration::minutes(30))->asContext()),
    );

Decision::given(new ShipmentProgress('a', paid: true, stockReserved: true))
    ->when($saga->expire(...), new ExpireReservation('a'))
    ->thenNothing();
```

`given()` takes the handler's states and other dependencies as positional or named PHP
arguments. Supply ready-to-use objects, including any test doubles. `when()` calls the
handler once, prepending the message if supplied. For a self-handling command, pass
its bound method alone. For example, an empty course state rejects a subscription.

```php
$command = new SubscribeStudentToCourseCommand('c', 's');

Decision::given(new CourseCapacityState(), new StudentSubscriptionState())
    ->when($command->decide(...))
    ->thenViolates('course.not_found');
```

Choose an [assertion](../../src/MessageHandling/Stateful/Testing/DecisionAssertions.php) for the outcome.

- `then(...$expected)` compares the complete sequence by value using PHPUnit, including
  duplicates and each `Send` context. A single return value counts as one item. Arrays
  contribute their values in iteration order.
- `thenNothing()` expects a successful decision returning `null`, `void` or an empty array.
- `thenViolates(...)` expects an `InvariantViolation` and compares all its codes in order.
  Exception messages can change independently. Other exceptions escape from `when()`.

The handler uses the supplied objects directly, including any services it calls. The test
skips the decision aspect, so Ultra does not resolve bindings, load or save state, publish
returned events or send returned commands. Use a
[decision integration test](decision-scenarios.md) to check those steps and transaction
behavior. See [IsolatedDecisionTest](../../src/MessageHandling/Tests/Stateful/IsolatedDecisionTest.php)
for runnable examples.

## Example

The [course commands](../../src/MessageHandling/Tests/Stateful/Example/Command) use the event-sourced [events](../../src/EventSourcing/Tests/State/Example/Event) and [states](../../src/EventSourcing/Tests/State/Example/State). The [guarantee suites](stateful.md#test-ownership-and-maintenance) exercise course creation, subscriptions and unsubscriptions alongside stored-state decisions.

## Symfony

When using Symfony, register `Ultra\StatefulMessageHandling\StatefulMessageHandlingExtension` for the decision aspect and `Ultra\Events\EventsExtension` to recognize returned events. Register `Ultra\EventSourcedState\EventSourcedStateExtension` when the handler injects event-sourced states.

## Pending events

If you wrap the store with `Ultra\EventStore\EventStoreUnitOfWork`, states can observe pending in-process events through `load()`, while optimistic concurrency still stays tied to the wrapped store’s persisted `AppendCondition`.
