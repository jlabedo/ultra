# Message handling

MessageHandling and MessageHandling_Compiler provide compiled routing and handler wrappers. MediatorInterface::send performs single dispatch to a matching handler and returns its result. EventBusInterface::publish performs multiple dispatch to matching event handlers with configured priorities.

Decision logic can be on the message itself or a separate handler. The stateful layer adds loading and optimistic protection for declared state parameters.

- [Stateful concepts and responsibilities](stateful.md)
- [Decision handler configuration and examples](decisions.md)
- [Decision integration tests](decision-scenarios.md)
- [Sagas and decisions triggered by events](sagas.md)
- [Asynchronous delivery](async.md)
- [Transactions and units of work](../transactions/README.md)

MessageContext is immutable. Propagated entries contain scalars, null or lists of those values; local entries prefixed with a dot can contain in-process values and are excluded by propagated(). MessageContextPropagator generates canonical UUIDv4 strings for new message IDs and defaults correlation to the message ID; child contexts receive a new message ID, retain correlation and record the parent's message ID as causation.

See [MediatorInterface](../../src/MessageHandling/Runtime/MediatorInterface.php), [EventBusInterface](../../src/MessageHandling/Runtime/EventBusInterface.php) and [MessageContext](../../src/MessageHandling/Runtime/MessageContext.php).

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
| Advice layers, priority and deterministic ties | [AdviceOrderingTest](../../src/MessageHandling/Tests/AdviceOrderingTest.php) |
| Immutable derived contexts and advice patches across success/failure | [AdviceContextTest](../../src/MessageHandling/Tests/AdviceContextTest.php) |
| Advice signatures, sender channels and independent compiled routers | [CompilationContractTest](../../src/MessageHandling/Tests/CompilationContractTest.php) |
| Propagated values and local in-process values | [ContextValuesTest](../../src/MessageHandling/Tests/ContextValuesTest.php) |
| IDs, correlation, causation and context through nested and queued dispatch | [ContextPropagationTest](../../src/MessageHandling/Tests/ContextPropagationTest.php) |

Async guarantees have their own [suite map](async.md#guarantee-suites). Follow the shared [test refactoring workflow](../development.md#refactoring-tests).
