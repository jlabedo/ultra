# Message handling

- [MediatorInterface::send()](../../src/MessageHandling/Runtime/MediatorInterface.php) selects one handler and returns its result.
- [EventBusInterface::publish()](../../src/MessageHandling/Runtime/EventBusInterface.php) invokes matching subscribers in priority order.

For decisions, [bind state parameters](decisions.md) and identify [additional dependencies](stateful.md#consistency-responsibilities).
For deferred handlers, check [delivery and retries](async.md). For nested sends, follow the
[outer unit of work](../transactions/README.md#unitofwork).

For event-driven decisions, see [sagas](sagas.md). To verify the compiled flow, use [decision scenarios](decision-scenarios.md).

## Database pipelines

The stores share an [implicit pipeline](../postgres/session.md#batching-store-reads)
when they use the same PostgreSQL session. Submit independent reads before awaiting
them. Finish dependent reads inside the handler, before the unit of work flushes.

When `StatefulMessageHandlingExtension` finds a service registered as
`Ultra\Postgres\Session`, `SynchronizeSession` runs at priority `-900` inside
`UnitOfWork`. It synchronizes the session when the outermost handler returns, so
pending SQL errors can prevent a flush. If handling fails, it drains the session
and preserves the original failure. Nested handlers share this boundary. Applications
with a named session can alias it to `Ultra\Postgres\Session`.

## Declaring handlers

Mark the message class with `#[Command]` or `#[Query]` from `Ultra\Messages\Attribute`.
Register events with [`#[Event]`](decisions.md#attributes). Choose **one** method attribute.

| Message | `#[Handles]` | `#[Decision]` |
| --- | --- | --- |
| Command | Mediator | Mediator with decision effects |
| Query | Mediator | Rejected at compilation |
| Registered event or subscription interface | Event bus | Event bus with decision effects |

```php
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Query;

#[Query]
final readonly class FindCourse
{
    public function __construct(public string $id) {}

    #[Handles]
    public function find(CourseRepository $courses): ?Course
    {
        return $courses->find($this->id);
    }
}
```

On a command or query, the method receives dependencies and accesses the message through
`$this`. On a separate service, type the first parameter with the message and put dependencies
after it. The compiler rejects both sources together and methods lacking a message.
Method names are free. Use `priority` on either attribute for event subscriptions.
For [decisions](decisions.md), enable `StatefulMessageHandlingExtension`.

To migrate, move the message declaration to the class, replace `#[SelfHandler]` and
`#[EventHandler]` with `#[Handles]`, and replace any pair containing `#[DecisionHandler]`
with just `#[Decision]`. Keep event priorities and [persistent names](async.md#persistent-message-types).
Review returned commands because [decisions now send them directly](stateful.md#commands-as-decision-effects).

## Custom routers

Tag the router interface with `TagNames::ROUTER` and declare one dispatch method.
The compiler calls the matcher with the handler method and the message class.
Return `RouteMatch::for()` to include the handler or `null` to skip it.

```php
use Ultra\MessageHandling\Attribute\RouteMatch;
use Ultra\MessageHandling\Attribute\SingleDispatch;
use Ultra\MessageHandling\MessageContext;

interface DocumentLookup
{
    #[SingleDispatch(matcher: static function (\ReflectionMethod $method, \ReflectionClass $message): ?RouteMatch {
        return 'fetch' === $method->name && $message->implementsInterface(Document::class)
            ? RouteMatch::for()
            : null;
    })]
    public function fetch(object $document, array|MessageContext $context = []): mixed;
}
```

`SingleDispatch` passes the declared message type and allows one handler per class.
`MultiDispatch` takes a `messageTag` for concrete message resources and a method returning
`void`. For each compatible handler, the matcher receives the concrete class, even when
the first parameter is an interface. It can filter by class attributes and set a priority
for each match. These checks run during compilation.

Use `#[Handles]` for discovery, or tag a service with `TagNames::HANDLER` and
`['method' => 'track']` to use your own method attributes. See the
[custom routing example](../../src/MessageHandling/Tests/RoutingTest.php) for both forms.

To run a router independently of Ultra’s default conventions, register
[`MessageRouterCompilerPass`](../../src/MessageHandling/Compiler/MessageRouterCompilerPass.php)
with a build directory and tag the router and handlers yourself.
Tag a message resource with `TagNames::SELF_HANDLER` and `['method' => 'fetch']`
to invoke that method on the message itself. The standalone compiler uses the tags
and matcher without requiring `#[Command]`, `#[Query]` or an event registration.
`MessageHandlingExtension` registers [`DefaultMessageDeclarations`](../../src/MessageHandling/Compiler/DefaultMessageDeclarations.php)
as a second compiler pass after routing. It validates the default declarations and builds
the command and query index used by decisions.

For custom Symfony compiler passes, routing runs at priority `0`. Default declarations
and queue collection follow at `-1`. Routing and stored state compilation share the
same state declarations, so either can run first. Register static [schema fragments](../schema/README.md#symfony-discovery)
before discovery at priority `1` so routing can read each table's `RowMapping` scope.
Register state resources before routing or stored state compilation reads them. Decisions and readers validate
[scope bindings](decisions.md#stored-state-scope) when routing is compiled.

## Message context

[MessageContext](../../src/MessageHandling/Runtime/MessageContext.php) is immutable.
Use scalars, null or lists of those values for propagated entries. Prefix local keys
with a dot to hold in-process values excluded by `propagated()`.

`MessageContextPropagator` generates canonical UUIDv4 strings for new message IDs.
Correlation defaults to the message ID. A child receives a fresh ID, keeps the correlation
and records its parent's message ID as causation.

## Handler metadata

A handler method can request [MessageMetadataInterface](../../src/MessageHandling/Runtime/MessageMetadataInterface.php)
to read `messageId(): string`, `correlationId(): string`, `causationId(): ?string` and
`occurredAt(): DateTimeImmutable`. The compiler constructs [MessageMetadata](../../src/MessageHandling/Runtime/MessageMetadata.php)
from the current context at invocation time, including changes made by advice.

For application fields, extend the readonly class and type the handler parameter with the concrete
subclass. It inherits the constructor and needs no service registration. Use the protected
`$this->context` for custom conversions. `requiredString()` throws `UnexpectedValueException` for a
missing, empty or non-string value.

```php
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\MessageMetadata;

final readonly class TenantMetadata extends MessageMetadata
{
    public function tenantId(): string
    {
        return $this->requiredString('tenant_id');
    }
}

final class PlaceOrderHandler
{
    #[Handles]
    public function __invoke(PlaceOrder $command, TenantMetadata $metadata): Order
    {
        return Order::place($command->items, $metadata->tenantId(), $metadata->occurredAt());
    }
}
```

[MessageContextPropagator](../../src/MessageHandling/Runtime/MessageContextPropagator.php) supplies
`occurred_at` from the configured `Ultra\Time\ClockInterface` (default `SystemClock`) when absent or null.
Each child gets its own occurrence time. An explicit time on the message takes precedence and
queued delivery retains it. Supply the string in `MessageMetadata::DATE_FORMAT`, for example
`2026-03-04T05:06:07.123456-03:00`. The typed accessor rejects malformed values.

Custom [propagators](../../src/MessageHandling/Runtime/MessageContextPropagatorInterface.php) must supply
the same metadata. The second argument to `createChildContext()` contains explicit child values.
Apply these after removing the parent date and before defaulting the child date.

## Compiled artifacts

Generated routers and handlers use class names derived from their content and output directory.
The same compilation in the same directory retains stable identities; changing generated code changes
the identity. Independent build directories have distinct identities, so applications with identical
routers, including empty mediators and event buses, can coexist in the same PHP process. Contextual
wrappers also include the output directory in their identities, and each application's routers resolve
its own handler services.

## Guarantee suites

The context's suites live in [MessageHandling/Tests](../../src/MessageHandling/Tests), including compiled routing and Postgres queue integration. Compiler fixtures and container support live under [Tests/Compiler](../../src/MessageHandling/Tests/Compiler); decision guarantees and their setup live under [Tests/Stateful](../../src/MessageHandling/Tests/Stateful).

| Guarantee | Suite |
| --- | --- |
| Single dispatch, self handlers, event subscriptions and priority | [RoutingTest](../../src/MessageHandling/Tests/RoutingTest.php) |
| Service injection and dependency slots supplied by advice | [HandlerDependenciesTest](../../src/MessageHandling/Tests/HandlerDependenciesTest.php) |
| Advice receives success/failure and cleanup runs on either path | [AdviceExecutionTest](../../src/MessageHandling/Tests/AdviceExecutionTest.php) |
| Dispatch advice runs once and execution advice follows the handler across queue delivery | [AdvicePhasesTest](../../src/MessageHandling/Tests/AdvicePhasesTest.php) |
| Advice layers, priority and deterministic ties | [AdviceOrderingTest](../../src/MessageHandling/Tests/AdviceOrderingTest.php) |
| Immutable derived contexts and advice patches across success/failure | [AdviceContextTest](../../src/MessageHandling/Tests/AdviceContextTest.php) |
| Advice signatures, sender channels and independent compiled routers | [CompilationContractTest](../../src/MessageHandling/Tests/CompilationContractTest.php) |
| Propagated values and local in-process values | [ContextValuesTest](../../src/MessageHandling/Tests/ContextValuesTest.php) |
| IDs, correlation, causation and context through nested and queued dispatch | [ContextPropagationTest](../../src/MessageHandling/Tests/ContextPropagationTest.php) |

Async guarantees have their own [suite map](async.md#guarantee-suites). Follow the shared [test refactoring workflow](../development.md#refactoring-tests).
