# Asynchronous delivery

Give each asynchronous handler a stable route that describes the work it performs.
For example, use `#[Asynchronous('shipment.expire-reservation')]` for the default queue
or `#[Asynchronous('orders.email-receipt', channel: 'emails')]` for a named queue.

The channel selects the sender. The route identifies one handler across all channels
served by the worker. Use a distinct route for each subscription to the same event.
Routes are case-sensitive. The `Asynchronous` attribute accepts names matching `[a-zA-Z0-9][a-zA-Z0-9._-]*`.
The worker's container rejects duplicate routes at compilation.

`AsyncHandlerProxy` writes the route to the `ultra.async.route` header.
`QueueWorker` looks it up directly in the compiled handler registry, so a queued
event reaches only the original subscription even if other subscribers have changed.
For standalone delivery without a router, tag each `MessageHandlerInterface` service
with `ultra.message_async_handler` and set the tag's `route` attribute.
Public service IDs alone do not register routes.

Preserve [route compatibility](#deployment-compatibility)
while messages are outstanding. For effects outside the database, plan for
[repeated delivery](#outbox-and-external-effects).

## Persistent message types

The PostgreSQL codec stores the concrete message type in `ultra.message.type`.
The type tells the codec which class to reconstruct. The route tells the worker which
handler to invoke. Several handlers can receive the same type.

Declare a stable name on each command sent through the PostgreSQL queue.
The `ultra/messages` package requires only PHP.

```php
use Ultra\Messages\Attribute\Command;

#[Command('shipment.expiration-check')]
final readonly class ExpireReservation
{
    public function __construct(public string $orderId) {}
}
```

For events, [`#[Event]`](decisions.md#attributes) already supplies the name. An
interface subscription uses the name on each concrete event. With `PostgresQueueStorage`,
the router compiler checks that every concrete asynchronous message declares exactly
one non-blank name and that each name identifies one class. Synchronous messages and
in-memory queues require no persistent name. Use `#[Command]` for an unnamed command. [Mapper configuration](../mapping/README.md)
controls normalizer generation independently.

When constructing the codec directly, provide the same mapping explicitly.

```php
use Ultra\MessageHandling_PostgresQueue\MapperAsyncEnvelopeCodec;
use Ultra\Messages\MessageTypeMap;

$codec = new MapperAsyncEnvelopeCodec($normalizer, new MessageTypeMap([
    'shipment.expiration-check' => ExpireReservation::class,
]));
```

An unregistered class fails before insertion. An unknown type follows the
[decode failure policy](#retries-and-dead-letters). The codec only resolves
names in its map.

## Schedule a command

Pass [`AsyncDispatch`](../../src/MessageHandling/Runtime/Async/AsyncDispatch.php) as a local
context option. Both the mediator and a [`Send` decision effect](stateful.md#commands-as-decision-effects)
accept this context as their second argument.

```php
use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\Time\Duration;

$mediator->send(
    new ExpireReservation($orderId),
    AsyncDispatch::delayedBy(Duration::minutes(30))->asContext(),
);
```

The schedule leaves routing unchanged. A synchronous handler runs immediately, even
when the context contains a delay. Mark the handler with `Asynchronous` to defer delivery.
Its proxy passes the schedule to the configured sender. Only propagated context entries
reach the worker.

The in-memory and PostgreSQL queues measure the delay from enqueue time. With a
[buffered sender](#outbox-and-external-effects), that happens at flush. For a known instant
use `AsyncDispatch::scheduledAt($datePoint)`. A worker can reserve the message once it is
due and committed. Delivery can happen later, so check the current state before acting.

### Reschedule or cancel an alarm

Use the same non-empty key and queue for every operation on an alarm. For example, schedule
a reservation expiry on the default queue, then repeat the send with a new deadline to move it.

```php
$key = 'reservation-expiry:' . $orderId;
$mediator->send(
    new ExpireReservation($orderId),
    AsyncDispatch::scheduledAt($deadline, key: $key, replace: true)->asContext(),
);
```

When the reservation is confirmed, inject
[`ScheduledMessageCanceller`](../../src/MessageHandling/Runtime/Async/ScheduledMessageCanceller.php)
and call `$alarms->cancel($key)` in the same unit of work as the confirmation.
`QueueExtension` aliases this interface to the default sender when its declared transport
class supports cancellation. For a named route, explicitly bind the argument to that
queue's sender. Both built-in queues support cancellation. A custom transport that only
implements [`AsyncMessageSender`](../../src/MessageHandling/Runtime/Async/AsyncMessageSender.php)
only needs to implement `enqueue()`.

- `cancel` removes all active messages for that queue and key, including delayed retries and
  leased messages. Repeated cancellation is harmless. It leaves no marker blocking later sends.
  Dead letters and replays without a key are unaffected.
- `replace: true` performs the same removal and inserts the new message atomically. Without
  replacement, several messages can share a key. The buffered sender applies operations in
  call order at flush. Clearing the buffer discards pending cancellations too.
- On PostgreSQL at `READ COMMITTED`, keyed enqueues, replacements and cancellations take a
  transaction-level advisory lock per table, queue and key, even when the key is absent.
  Acknowledgement of a keyed delivery takes that same lock for the originating queue before
  deleting the leased row. A worker can acknowledge and reschedule the same key in one
  transaction while another writer waits. The waiting writer sees the replacement after commit.
  The lock lasts through the outer transaction. Concurrent writers take effect in lock order.
  A cancellation after a replacement removes it. A replacement after cancellation schedules
  a new alarm. Use a consistent order when touching multiple keys to reduce deadlocks.
  This ordering guarantee requires all writers to use the protocol and the stated isolation level.
  As in `QueueWorker`, reserve before opening the handler transaction. Reserving inside it
  would hold the row lock before acknowledgement acquires the key lock.
- A worker that already reserved the message may still execute it. Removing the lease prevents
  its later release or acknowledgement from changing a new alarm. Check the current reservation
  status and deadline in the handler before expiring it, including after a reschedule.

### Prevent an obsolete delivery from restarting a recurring alarm

The [invoice reminder example](../../src/MessageHandling/Tests/Stateful/Example/Reminder)
records a reminder every 24 hours while reminders are enabled. It counts occurrences in
stored state so it can demonstrate retries without sending external email.

1. Send `new SetInvoiceReminders($invoiceId, true)` to start or move the next reminder.
   The [decision](../../src/MessageHandling/Tests/Stateful/Example/Reminder/SetInvoiceReminders.php)
   advances the stored generation and replaces the alarm for that invoice.
2. [ReminderDue](../../src/MessageHandling/Tests/Stateful/Example/Reminder/ReminderDue.php)
   carries the generation. The handler ignores missing, disabled or superseded plans.
   A current delivery records one occurrence, advances the generation and schedules the next one.
3. Send `new SetInvoiceReminders($invoiceId, false)` to disable the plan and
   [cancel the alarm](../../src/MessageHandling/Tests/Stateful/Example/Reminder/CancelReminder.php).
   Keep the disabled row so re-enabling cannot reuse an old generation.

A generation check covers changes committed before the handler reads the plan. If cancellation
commits after that read, the [optimistic expectation](stateful.md#consistency-responsibilities)
on the plan fails at flush before the worker can enqueue its next occurrence. This requires
the plan and queue to share a transaction. The queue key alone does not enforce this rule.

## Consume a queue

The worker reserves a delivery, executes the handler and acknowledges it.
Routing, lookup, execution and acknowledgement failures are reported to the queue and
propagate to the caller. `drain()` stops at the first failure. Report the failure and
resume polling for ready work, including [retries](#retries-and-dead-letters).
PostgreSQL uses leases and `SKIP LOCKED`. Renew long-running leases through the receiver.

Inject `QueueWorker` to consume any registered queue. Both entry points accept an
optional list of queue names:

```php
$worker->processOne();                  // At most one delivery across all queues
$worker->drain('emails', 'notifications'); // All available deliveries on these queues
```

Each reservation returns the oldest enqueued message that is currently available
in the selected queues. Omit the filter to select all queues in the receiver's store.
The order of names in the filter has no effect. A delayed or leased message can be
passed over and a released message retains its enqueue position. `drain()` exits
when the receiver finds no eligible message. The compiled worker rejects unknown
queue names before reserving a delivery.

Use one receiver and one handler registry for all the logical queue names in a
worker. PostgreSQL senders share the messages table and envelope codec. Named
in-memory senders and their receiver share an `InMemoryStorage`. Tag a named sender
with `ultra.message_async_sender` and use its logical queue name for the `channel`.
A reservation carries its originating queue and lease token through acknowledgement,
renewal and release. A separate store or codec requires its own deployment of the worker.

UltraBundle loads `QueueExtension` and `UnitOfWorkExtension` automatically. In a standalone container, register both extensions to supply the receiver, worker, commands and shared unit of work. Install `MessageHandlingExtension` when the application also uses compiled message routes.

With Symfony Console, `bin/console ultra:queue:drain` calls the same worker.
Pass queue names as positional arguments to restrict consumption, for example
`bin/console ultra:queue:drain default notifications`. To bound the run, use
`bin/console ultra:queue:drain --time-limit=30 notifications`. The limit is elapsed
time in seconds and accepts fractions. The worker checks it before each reservation.
An in-flight delivery can finish after the deadline. Zero processes no deliveries.
Omitting the option drains until the selected queues have no eligible delivery.

## Inspect an in-memory queue

`InMemoryQueue::pendingEnvelopes()` returns envelopes for that queue name in enqueue
order, keyed by message ID. It includes delayed and leased deliveries, excludes dead
letters and leaves leases and attempt counts unchanged. [Decision integration tests](decision-scenarios.md)
use this view to inspect a step without consuming its messages.

The default in-memory queue created by `QueueExtension` uses the registered
`Ultra\Time\ClockInterface` when available. Otherwise it uses the system clock.

## Retries and dead letters

`PostgresAsyncQueue` and `InMemoryQueue` use an [`AsyncRetryPolicy`](../../src/MessageHandling/Runtime/Async/AsyncRetryPolicy.php).
The default allows five delivery attempts, including the first reservation, with immediate retries. Pass a
policy to the queue constructor to choose the total number of attempts and a fixed delay after a reported
failure. Each enqueue records the sending queue’s policy for that message. A manual `release()` can specify
its own delay.

```php
$queue = new PostgresAsyncQueue(
    $connection,
    $codec,
    queueName: 'notifications',
    retryPolicy: new AsyncRetryPolicy(maxAttempts: 3, retryDelay: Duration::seconds(10)),
);
```

Each reservation consumes an attempt. A release at the limit moves the message to the dead-letter queue.
Postgres also applies the policy when decoding the reserved envelope fails. When a worker abandons its
final lease, the next reservation poll that encounters the expired lease quarantines the message. Only the
current lease token can acknowledge, release or renew a reserved message.

Postgres persists dead letters in the same table, scoped by queue name. They are excluded from delivery
and replacement by schedule key. `InMemoryQueue` provides the same operations for in-process use.
Use the [`DeadLetterQueue`](../../src/MessageHandling/Runtime/Async/DeadLetterQueue.php) API on the queue instance:

```php
$count = $queue->countFailed();
$page = $queue->listFailed(limit: 25);
if ([] !== $page) {
    $next = $queue->listFailed(limit: 25, after: $page[array_key_last($page)]->cursor());
}
$letter = $queue->inspectFailed(new AsyncMessageId($messageId));
$replayed = $queue->replayFailed(new AsyncMessageId($messageId));
```

Lists are ordered by failure time and message ID. Pass the last letter’s cursor as `after` to continue
strictly after that pair. The cursor works even if earlier letters or the cursor row have been replayed
or deleted. Each page reads the current queue. A new failure at or before the cursor will only appear
on a fresh scan. The default page size is 100.

Each dead letter carries the message ID, attempt count,
failure time, failure message and exception class when available. Postgres exposes the stored body,
headers and propagated attributes without calling the application decoder. In memory, inspection exposes
the original envelope. `inspectFailed()` returns `null` when the ID is absent from the queue's dead letters.

Replay atomically returns one dead letter to the original queue with its original ID and envelope. It is
available immediately with a fresh attempt budget and no schedule key. `replayFailed()` returns `true`
when it requeues the message and `false` if the ID is absent from the queue's dead letters.

To permanently discard one failure, call `$queue->discardFailed($messageId)` with an `AsyncMessageId`.
It returns `true` only if it deleted a dead letter from this queue. For application-managed retention,
`$queue->purgeFailedBefore($before, limit: 1000)` deletes up to 1000 letters by default, oldest first,
and returns the number deleted. Only failures strictly earlier than the supplied `Instant` qualify.
Repeat the call for further batches. Both listing and purging require a positive limit.
Neither operation removes active messages. Ultra schedules no automatic purge.

Use [Time](../time/README.md) values to schedule a message. `AsyncDispatch::scheduledAt()` and
`AsyncEnqueueOptions::$availableAt` take an `Instant`. For a relative delay use
`AsyncDispatch::delayedBy()` with a `Duration`. A message becomes available at its scheduled
instant. `AsyncDelivery::$leasedUntil` is the `Instant` through which the reservation holds.
The message becomes eligible for redelivery once the clock passes that instant.
`DeadLetter::$failedAt` records the failure as an `Instant`.

### Manage dead letters from Symfony Console

With Symfony Console installed, `QueueExtension` registers five commands. Each targets one
registered sender implementing `DeadLetterQueue`. Omit `--queue` for `default`. An unknown queue
or a sender without dead letter support is rejected. In-memory queues only contain messages
from the current process.

```bash
bin/console ultra:queue:failed:list --queue=emails --limit=25 --format=json
bin/console ultra:queue:failed:list --queue=emails --limit=25 --after="$cursor"
bin/console ultra:queue:failed:show "$id" --queue=emails
bin/console ultra:queue:failed:replay "$id" --queue=emails
bin/console ultra:queue:failed:discard "$id" --queue=emails
bin/console ultra:queue:failed:purge --queue=emails --before=2026-01-01T00:00:00Z --limit=100 --dry-run
```

All commands default to text output. Use `--format=json` for a single JSON object.
`list` returns up to 100 summaries by default. Pass its `nextCursor` unchanged as `--after`
on the same queue. A null JSON cursor means there is no further page. Only `show` includes
the envelope, which can contain sensitive data. PostgreSQL exposes the stored body without
decoding the application message. `replay` immediately requeues the message for a worker.

`discard` and `purge` prompt before deleting. Pass `--force` to skip confirmation, required
for deletion in non-interactive or JSON mode. `purge` requires an ISO timestamp with an
explicit offset or Z. Each invocation deletes one batch strictly before that instant, oldest
first, with a default limit of 1000. Use `--dry-run` to see the count and IDs without deleting
anything, even with `--force`. A preview does not reserve the messages.

## Outbox and external effects

`Ultra\MessageHandling\Async\AsyncQueueUnitOfWork` buffers enqueues. For manual assembly
with a cancellable transport, use [`ScheduledQueueUnitOfWork`](../../src/MessageHandling/Runtime/Async/ScheduledQueueUnitOfWork.php)
for both sending and cancellation. Register that same instance once as a participant.
`Ultra\MessageHandling\Async\AsyncReceiverUnitOfWork` buffers acknowledgements. Compose them with application writes in the same unit of work and transaction connection. With PostgresAsyncQueue, both enqueues and cancellations commit atomically with those writes. Declaring a handler with `Asynchronous` alone does not establish this configuration.
`QueueExtension` and `UnitOfWorkExtension` buffer the default sender and each tagged named
sender. The compiled route and an injected named sender share one buffer per sender service.
Operations keep their call order within that buffer. There is no ordering guarantee across
different senders. A handler failure before flush discards pending operations. A rollback
after flush undoes the writes on the shared transaction connection.

For PostgreSQL, use [`PostgresQueueStorage::sender($container, $name)`](../../src/MessageHandling/PostgresQueue/PostgresQueueStorage.php)
to register and inject an application sender. Infrastructure that already controls its DBAL
transaction can use `PostgresQueueStorage::rawSender($container, $name)` to write immediately
on that connection. Dead letter commands also access the underlying transport directly.
With synthetic services supplied after container compilation, only the compiled route uses
the buffer. A direct reference to the supplied object still accesses the raw transport.

`QueueWorker` requires the same `UnitOfWork` as the compiled handlers. It runs each
handler and its acknowledgement in a single `run()` call, including with an in-memory queue.
A failed handler or flush releases the delivery for retry. If the handler catches a nested
failure and the unit of work remains rollback-only, the worker releases the delivery and
throws before acknowledging it. The worker can run without
a message router. When dispatching through a buffered sender outside a handler, wrap
the send in `run()` or flush explicitly before draining the queue.

Both buffers consume completed operations after a successful flush, following the
[unit-of-work lifecycle](../transactions/README.md#core-contract).

An external action can succeed before queue acknowledgement fails. An outbox does not make that action atomic with acknowledgement. Use a stable idempotency key or reliable reconciliation when the external service supports it. Without that support, retrying an ambiguous outcome can duplicate the action, while avoiding retry can lose it.

## Deployment compatibility

To include the PostgreSQL queue table and its partial indexes in
[`bin/console ultra:schema:generate`](../schema/README.md#from-symfony), declare the schema in `UltraBundle`:

```yaml
ultra:
    async_queue:
        postgres:
            connection: database_connection
            table_prefix: async_queue_
```

`table_prefix` defaults to `async_queue_`. Use the same unqualified prefix when constructing
`PostgresAsyncQueue`. This configuration wires the PostgreSQL sender, receiver, mapper codec and migration schema. The sender and receiver participate in the unit of work when it is installed. Standalone containers can install `PostgresQueueStorage` with the connection service ID and table prefix.

Apply the generated migration before starting workers on an existing queue. The worker uses the generated `enqueue_position` for reservation order and the stored
`max_attempts` and `retry_delay_us` for retries. Replaying a dead letter gives it a new enqueue position.

Keep the type name when renaming a message class and the route when renaming a handler,
changing advice or rebuilding in another directory. Keep the payload decodable and the original queue served while delayed messages,
retries or replayable dead letters remain. Never reuse a route for unrelated work.
Deploy workers that recognize a new type or route before producers start sending it.
Applications must still handle duplicate delivery.

See [QueueWorker](../../src/MessageHandling/Runtime/Async/QueueWorker.php) and [PostgresAsyncQueue](../../src/MessageHandling/PostgresQueue/PostgresAsyncQueue.php).

## Measure PostgreSQL alarm batches

With multiple operations in one sender buffer, PostgreSQL implements the optional
[`ScheduledMessageBatch`](../../src/MessageHandling/Runtime/Async/ScheduledMessageBatch.php)
contract. A batch containing keyed operations takes one savepoint inside the flush transaction,
acquires the distinct advisory locks in sorted order with one query, then applies writes in
call order. The ordering applies within that batch. Locks held by earlier acknowledgements,
other senders or application writes still need a consistent order across transactions.
Unkeyed batches skip the schedule locks. Other transports use individual calls.

Run the [benchmark](../../src/MessageHandling/Tests/Benchmark/alarms.php) from the repository
root with `ULTRA_TEST_POSTGRES_DSN` set. Use the [direct Docker network](../development.md#direct-postgresql-benchmarks)
for comparisons. Arguments are the batch size and an odd sample count.

```sh
php src/MessageHandling/Tests/Benchmark/alarms.php 100 1 --trace
php src/MessageHandling/Tests/Benchmark/alarms.php 100 9
php src/MessageHandling/Tests/Benchmark/alarms.php 500 9
```

The benchmark rotates unkeyed inserts, keyed inserts, replacements and cancellations.
It seeds one message per key for the last two cases. Each sample checks the remaining IDs,
keys, order and transaction completion. Timings cover one flush including commit and exclude
setup, buffering, one warmup per case and validation. Trace mode counts driver calls excluding
preparation, including transaction boundaries. It does not measure latency.

## Guarantee suites

These suites belong to [MessageHandling/Tests](../../src/MessageHandling/Tests), alongside the [routing and context guarantees](README.md#guarantee-suites).

| Guarantee | Suite |
| --- | --- |
| Deferred single dispatch, mixed event subscriptions, stable routes across builds and sender channels | [AsyncRoutingTest](../../src/MessageHandling/Tests/AsyncRoutingTest.php) |
| Dispatch versus execution advice for inline and queued handlers | [AdvicePhasesTest](../../src/MessageHandling/Tests/AdvicePhasesTest.php) |
| Release and exception propagation; drain stops on lookup, execution or acknowledgement failure | [DeliveryOutcomeTest](../../src/MessageHandling/Tests/DeliveryOutcomeTest.php) |
| Dead letter commands, queue selection, pagination and confirmation | [DeadLetterCommandTest](../../src/MessageHandling/Tests/DeadLetterCommandTest.php) |
| Bounded retries, quarantine, pagination, replay and removal | [DeadLetterQueueTest](../../src/MessageHandling/Tests/DeadLetterQueueTest.php) |
| Reservation ownership, expiry, renewal, stale deliveries and concurrent reservations | [QueueLeaseTest](../../src/MessageHandling/Tests/QueueLeaseTest.php) |
| Relative/absolute scheduling, release delay and invalid options | [QueueSchedulingTest](../../src/MessageHandling/Tests/QueueSchedulingTest.php) |
| Queue-name isolation for replacement, reservation and acknowledgement | [QueueIsolationTest](../../src/MessageHandling/Tests/QueueIsolationTest.php) |
| Replacement, cancellation and concurrent writes during acknowledgement and rescheduling | [QueueReplacementTest](../../src/MessageHandling/Tests/QueueReplacementTest.php) |
| Standalone type names and reverse lookup | [MessageTypeMapTest](../../src/MessageHandling/Tests/MessageTypeMapTest.php) |
| Missing and conflicting message types at compilation | [CompilationContractTest](../../src/MessageHandling/Tests/CompilationContractTest.php) |
| Stable message types across builds, persistent bodies, headers and propagated attributes | [EnvelopeRepresentationTest](../../src/MessageHandling/Tests/EnvelopeRepresentationTest.php) |
| Recurring reminders, stale deliveries and a concurrent cancellation | [ReminderTest](../../src/MessageHandling/Tests/Stateful/ReminderTest.php) |
| Default and named sender buffers, cancellation, acknowledgement and rollback visibility | [QueueTransactionTest](../../src/MessageHandling/Tests/QueueTransactionTest.php) |

Run `bin/phpunit --group slow src/MessageHandling/Tests/QueueReplacementTest.php` for the
two-process PostgreSQL races with a competing cancellation or replacement.

Lease, scheduling and replacement cases run against memory and Postgres through providers. Persistence cases use independent connections to observe transaction visibility and competing reservations. Transaction ordering and EventStore behavior remain owned by their respective contexts; these suites verify queue participation in that composition.

Use the shared [test refactoring workflow](../development.md#refactoring-tests).
