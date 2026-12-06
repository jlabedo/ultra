# Projection

A projection materializes EventStore history through a [CacheRefresh work](../cache-refresh/README.md). Projection owns event routing, ordered application, persistence participants and the serialized EventStore checkpoint. CacheRefresh stores that checkpoint and owns scheduling, replay exclusion and the transition to live writes. PostgreSQL and in-memory deployments use the same projection runtime.

## Execution modes

```php
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\ProjectionMode;

#[Projection(
    name: 'account_balance',
    partitionBy: 'accountId',
    mode: ProjectionMode::Synchronous,
)]
final class AccountBalanceProjection
{
    // ProjectionHandler methods update projection-owned tables.
}
```

| Mode | Application | History and activation |
| --- | --- | --- |
| `Asynchronous` (default) | Workers apply persisted batches | CacheRefresh stores one checkpoint per work |
| `Synchronous` | Append transactions apply events once the projection is live | Reconstruct in `building`, then explicitly activate |

The execution mode is fixed for a projection identifier and its read model. To replace an
asynchronous projection with a synchronous one, give the new projection its own identifier
and read model, then reconstruct and activate it. Changing the mode in place is outside
the contract and goes undetected by asynchronous execution. Deployments are responsible
for enforcing this rule.

`partitionBy` is required in both modes. Managed synchronous appends reject
handled events missing that identifier. Historical events must also carry it
to participate in partitioned reconstruction.

Synchronous execution inherits the event store's concurrency guarantees. It does
not serialize writers by projection partition, bucket or checkpoint. Concurrent
handlers updating the same row must use appropriate atomic operations or storage
locking. Replay can choose a different order between independent events; reproducible
read models need commutative effects or a deterministic conflict rule.

## PostgreSQL asynchronous projections

With `PostgresProjectionImplementation`, each asynchronous projection starts with one [CacheRefresh work](../cache-refresh/README.md) covering buckets 0–255. A matching append hashes each partition identifier and invalidates each touched work once, without tags, in the same transaction as the events. The first matching append registers the work. To start from existing history before another append, run:

```bash
bin/console ultra:projection:register <projection-id>
```

For a staged deployment on a shared queue, use the [offline backfill and activation commands](../cache-refresh/README.md#deploy-a-new-family-offline) with the projection family instead.

Registration schedules the initial replay. Repeating it preserves the read model and cursor. The command returns after registration commits. One queue delivery can process several pages under the [CacheRefresh page budget](../cache-refresh/README.md#worker-and-recovery). Each page reads a bounded batch from the persistent EventStore, applies and flushes it through `ProjectionRuntime`, and commits the complete serialized checkpoint, including gaps. A redelivered wake cannot apply a committed batch twice.

In Symfony, the shared `QueueWorker` consumes these deliveries. Call `processOne('cache-refresh')` or `drain('cache-refresh')` to select this queue. With the [MessageHandling console command](../message-handling/async.md#consume-a-queue), run `ultra:queue:drain cache-refresh` to drain available deliveries and exit. The same consumer processes historical batches of synchronous projections.

Configure `ultra.async_queue.postgres` with the same DBAL connection service as the projection. The projection uses the raw sender for the logical queue `cache-refresh` so its wake commits with the invalidation. The projection storage prefix identifies the namespace shared by its projection families; keep it stable across restarts. Symfony includes the cache and queue schema fragments for PostgreSQL projection storage. Apply the migration before using the producer or worker. Standalone callers can use `PostgresProjectionImplementation::createRefreshQueue()` and `createRefresh()` with the persistent EventStore and the catalog. See the [integration tests](../../src/Projection/Tests/PostgresProjectionRefreshTest.php).

A newly registered work starts at the beginning of the journal. Existing populated read models with legacy segment checkpoints require an explicit migration or a fresh read model rebuilt from history. Disable the former projection workers before changing ownership.

### Manual split and merge

```bash
bin/console ultra:projection:segments split orders 0 255
bin/console ultra:projection:segments merge orders 0 255
```

Split takes the exact inclusive bounds of an existing segment and divides it at its midpoint. Merge takes the inclusive bounds of two or more adjacent segments. These commands apply to asynchronous projections. Writers take a shared transaction lock per affected projection before routing. A topology change takes its exclusive counterpart and waits for active batches on the retiring works. Replacement works and their wakes commit together.

Each projection has its own CacheRefresh family. With the default namespace, `orders` uses the family `projection:orders` and starts with the work key `0-255`. A split replaces this work with `0-127` and `128-255` in the same family. Producers look up the exact families affected by the append and route each bucket to its range. Each family has a handler bound to its projection. Synchronous projections keep the single work key `0-255`.

A custom PostgreSQL storage prefix qualifies the namespace. For example, prefix `reporting_` yields `projection[reporting_]:orders`. The prefix inside the brackets is URL-encoded and the projection identifier is used verbatim.

Each child inherits the complete checkpoints for its range. A merged work keeps its former ranges and their individual checkpoints inside one cursor. Each batch visits ranges in rotation within its event budget. Adjacent ranges with identical checkpoints can be read together. For existing works, stop producers and workers while moving each work to its projection's family and setting its key to the inclusive range. Preserve the work IDs and cursors so pending wakes still address the same work. Deploy compatible producers and workers before resuming.

## Projection handlers

Annotate a public method with `#[ProjectionHandler]` and type its first parameter with the
event class marked `#[Event]`. The runtime passes the deserialized payload. To access
metadata, declare a non-nullable, non-variadic second `array` parameter passed by value, as in
`onAccountCredited(AccountCredited $event, array $metadata)`. The projection definition
validates the signature, including during Symfony container compilation.

A second parameter typed `Ultra\EventStore\Event` receives the envelope instead.
For example, `onAccountCredited(AccountCredited $event, Event $envelope)` can read
`$envelope->occurredAt` during live execution and replay.

For an array parameter, the runtime passes the `Event::$metadata` array as received. For live synchronous
execution the array comes from the event supplied to `append()`. Workers and managed
reconstruction receive the array from the event loaded from storage. See the
[event metadata contract](../event-sourcing/event-store.md#event-metadata) for the default
value and the responsibilities of direct append callers.

## Transactional append integration

[ProjectingEventStore](../../src/Projection/Runtime/ProjectingEventStore.php) is the
single append integration, replacing the activity-only decorator. The composition is:

```text
Direct application -> ProjectingEventStore -> persistent EventStore
Buffered application -> EventStoreUnitOfWork -> ProjectingEventStore -> persistent EventStore
```

It groups matching events by projection and preserves their order within each group. Each synchronous event must carry the partition identifier. Unmatched appends take the ordinary event store path. For matching work the decorator opens or joins the source transaction, resolves phases, persists the events, applies the live batches and records building invalidations. Use the same connection for the journal, queue and projection writes. An exception marks a joined DBAL transaction rollback-only.

The ordinary application `UnitOfWorkRunner` stays unchanged. No global preparation
phase or dependency on parent composite participant order is introduced.

## Projection-owned persistence

[ProjectionRuntime::applyBatch()](../../src/Projection/Runtime/ProjectionRuntime.php)
shares batch application between append, worker execution and activation. It calls
`apply()` for each event, the optional `ProjectionFlush` hook, and then the projection's
persistence participants. Buffers are cleared on both success and failure. All writes
remain in the enclosing transaction; an outer rollback undoes successful batch writes too.

A projection can write SQL directly through the transaction's connection. For buffering,
it can implement `Ultra\UnitOfWork\UnitOfWork` itself, or declare private repository
service IDs:

```php
#[Projection(
    name: 'account_balance',
    partitionBy: 'accountId',
    mode: ProjectionMode::Synchronous,
    unitOfWork: [AccountBalanceRepository::class],
)]
```

The hook may finalize accumulated operations; repositories perform the actual persistence.
Symfony removes owned participants from the parent composite collection. A participant
cannot be shared between projections. Without Symfony, pass participants as the fourth
argument to `ProjectionRuntime`; a projection implementing `UnitOfWork` is included
automatically. Do not also put them in the application composite. They must be dedicated
to projection writes and must not feed work into other independently flushed participants.
Projection handlers must not append new domain events or perform irreversible external effects.

### Mapped row sets in Symfony

Compile the projection's buffers into a [named MappedTable coordinator](../stored-state/mapped-table.md#compile-row-sets-from-schema).
Inject a buffer into a repository by its service ID. The projection receives the repository by constructor
injection. Register the coordinator as a persistence participant on the projection service.

```yaml
services:
    App\Projection\DocumentLibraryProjection:
        autowire: true
        autoconfigure: true
        tags:
            - { name: ultra.projection.persistence, service: library.persistence }
```

The runtime runs participants in declaration order (attribute entries, service tags,
then the projection itself if it implements `UnitOfWork`). A runtime processes one batch at a time.
Live handlers and replay reuse the same services. The application coordinator retains
its own buffers throughout a synchronous append. Configure the projection's repository with its dedicated
buffer. Commands can use a separate read interface for the projected data.

An asynchronous projection can opt into [single-writer mapped row sets](../stored-state/mapped-table.md#single-writer-mode)
when its deployment serializes writes to the table, including replay and worker takeover.
The V1 worker serializes historical writes per work. Live producers can write concurrently.

PostgreSQL participants must use the transaction's connection. Symfony checks the built-in PostgreSQL
adapters' direct connection references. Custom factories and supplied instances must use the same connection.
The [Symfony event sourcing example](../../examples/symfony-event-sourcing/README.md) exercises a
repository and a transactional projection buffer.

## Managed reconstruction

A new work starts in `building`. A matching append registers missing work and schedules replay in its transaction. The operator can register it before an append. A caught-up synchronous projection stays in `building` until explicit activation.

```bash
bin/console ultra:projection:rebuild <projection-id> --batch-size=100
bin/console ultra:projection:rebuild <projection-id> --activate
```

The first command catches up in bounded transactions. The second catches up, acquires the exclusive CacheRefresh work lock, drains the remaining journal and commits the read model, cursor and `live` phase together. A failed cutover leaves the work eligible for historical replay. A stale delivery can be acknowledged safely. Live appends apply the original batch and metadata in the source transaction. To replace a projection, create its new tables through a migration, give the new definition a distinct ID (for example `order_summary_v2`), and register it. The two versions have independent cursors. Keep readers on the old model during replay, then switch them once the new model is ready. Retire the old definition and its storage separately.

### Storage and deployment

```yaml
ultra:
    projection:
        postgres:
            table_prefix: reporting_
```

The prefix identifies the namespace of the projection families. Keep it stable. Apply the CacheRefresh and queue schemas before deploying writers. Existing CacheRefresh works acquire the default building phase through the schema migration. For a populated model using the former projection state and segment tables, stop its writers and workers and migrate the checkpoint and phase explicitly or rebuild a fresh model. Before live activation, deploy compatible handlers to every writer and drain older writers. Each matching producer checks the synchronous definition signature under the work lock.

## In-memory execution

`InMemoryProjectionImplementation` uses the session’s in-memory work store. Call `ultra.projection.refresh.consumer`’s `processOne()` or `drain()` to run scheduled batches. Sharing an `InMemoryStorage` preserves cursor, phase and pending work across container reboots in the same process. See the [test profile](../testing/in-memory.md#synchronous-projections).

## Partition ordering

For worker execution, the partition dimension declares which events require ordered processing. Events
sharing the same value of that dimension are processed in event-store order;
there is no processing-order guarantee across different partition values.
Projection authors must choose a dimension that covers their ordering dependencies.
This enables horizontal scaling and reduces contention. Buckets and segments are
execution units that group logical partitions; they do not establish an ordering
contract between independent partitions.

ProjectionRuntime currently dispatches through handler metadata and dynamic
method calls. This is a deliberate readability trade-off: the expected gain from
generated dispatch does not justify its additional complexity.

## Guarantee suites

[Managed activation](../../src/Projection/Tests/ManagedActivationTest.php) covers replay, explicit cutover, rollback and independent projection versions. [PostgreSQL concurrency](../../src/Projection/Tests/ActivationConcurrencyTest.php) exercises independent connections and a writer blocked during activation. [Synchronous execution](../../src/Projection/Tests/SynchronousExecutionTest.php) covers source transactions, metadata and private persistence. [Asynchronous delivery](../../src/Projection/Tests/PostgresProjectionRefreshTest.php) covers late commits and redelivery. [Segment topology](../../src/Projection/Tests/SegmentTopologyTest.php) covers replacement, concurrent workers and producer routing.

## Asynchronous projection benchmarks

The [segment benchmark](../../src/Projection/Tests/Benchmark/async.php) targets historical checkouts with the segment coordinator. Select an earlier checkout with its `--checkout` option.

The [queue comparison](../../src/Projection/Tests/Benchmark/queue-comparison.php) runs the same inventory workload against either the last Coordination implementation (`b7d7ab1e`) or CacheRefresh. Pass a checkout with its own installed dependencies and a scenario. Add `--trace` to count database calls by phase, including transaction commands. Both use the PostgreSQL queue, a single worker, three initialized projections with one segment each, the query-streams event store and 32-event refresh pages. Each invocation creates and drops its own schema in the test database selected by `ULTRA_TEST_POSTGRES_DSN`.

```sh
php src/Projection/Tests/Benchmark/queue-comparison.php /path/to/coordination backlog
php src/Projection/Tests/Benchmark/queue-comparison.php . backlog
```

- `backlog` appends 512 events in batches of 16, then drains the queue.
- `sparse` appends 64 individual events and drains after each append.
- `unmatched` appends 512 events handled by no projection in batches of 16, then drains once.

The mixed scenarios include 25% unmatched events. Each sample checks all three read models outside the timed sections and reports cumulative producer time, drain time (including empty reservations) and delivered message count as JSON. Warm up each scenario and checkout once, then alternate checkout order over repeated samples.
