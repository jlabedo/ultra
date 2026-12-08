# Projection

A projection materializes EventStore history through a [CacheRefresh work](../cache-refresh/README.md). Projection owns event routing, ordered application, persistence participants and the serialized EventStore checkpoint. CacheRefresh stores that checkpoint and owns pending refresh requests and batch exclusion. PostgreSQL and in-memory deployments use the same projection runtime.

## Declaring a projection

```php
use Ultra\Projection\Attribute\Projection;

#[Projection(
    name: 'account_balance',
    partitionBy: 'accountId',
)]
final class AccountBalanceProjection
{
    // ProjectionHandler methods update projection-owned tables.
}
```

`partitionBy` selects the domain identifier used to route and replay events. The projection
processes only handled events that carry this identifier. Workers apply persisted events and
commit the read model and checkpoint together.

## PostgreSQL asynchronous projections

With `PostgresProjectionImplementation`, each asynchronous projection starts with one [CacheRefresh work](../cache-refresh/README.md) covering buckets 0–255. A matching append hashes each partition identifier and invalidates each touched work once, without tags, in the same transaction as the events. The first matching append registers the work. To start from existing history before another append, run:

```bash
bin/console ultra:projection:register <projection-id>
```

Registration records the initial replay request and returns after commit. Repeating it preserves the read model and cursor. Run the [CacheRefresh worker](../cache-refresh/README.md#worker-and-recovery) when the application wants to advance replay. Each batch reads from the persistent EventStore, applies and flushes through `ProjectionRuntime`, and commits the complete serialized checkpoint, including gaps. A restarted worker resumes from the committed checkpoint.

In Symfony, run `bin/console ultra:cache-refresh:drain` to process available batches and exit. Pass the family name (for example `projection:orders`) to process only that projection. See [CacheRefresh setup](../cache-refresh/README.md#postgresql-setup) for application scheduling and staged deployment.

The projection storage prefix identifies the namespace shared by its projection families. Keep it stable across restarts. Symfony includes the CacheRefresh schema fragment for PostgreSQL projection storage. Apply the migration before using the producer or worker. Standalone callers can use `PostgresProjectionImplementation::createRefresh()` with the persistent EventStore and the catalog. See the [integration tests](../../src/Projection/Tests/PostgresProjectionRefreshTest.php).

A newly registered work starts at the beginning of the journal. Existing populated read models with legacy segment checkpoints require an explicit migration or a fresh read model rebuilt from history. Disable the former projection workers before changing ownership.

### Manual split and merge

```bash
bin/console ultra:projection:segments split orders 0 255
bin/console ultra:projection:segments merge orders 0 255
```

Split takes the exact inclusive bounds of an existing segment and divides it at its midpoint. Merge takes the inclusive bounds of two or more adjacent segments. Writers take a shared transaction lock per affected projection before routing. A topology change takes its exclusive counterpart and waits for active batches on the retiring works. Replacement works and their initial requests commit together.

Each projection has its own CacheRefresh family. With the default namespace, `orders` uses the family `projection:orders` and starts with the work key `0-255`. A split replaces this work with `0-127` and `128-255` in the same family. Producers look up the exact families affected by the append and route each bucket to its range. Each family has a handler bound to its projection.

A custom PostgreSQL storage prefix qualifies the namespace. For example, prefix `reporting_` yields `projection[reporting_]:orders`. The prefix inside the brackets is URL-encoded and the projection identifier is used verbatim.

Each child inherits the complete checkpoints for its range. A merged work keeps its former ranges and their individual checkpoints inside one cursor. Each batch visits ranges in rotation within its event budget. Adjacent ranges with identical checkpoints can be read together. For existing works, stop producers and workers while moving each work to its projection's family and setting its key to the inclusive range. Preserve the work IDs and cursors so pending requests still address the same work. Deploy compatible producers and workers before resuming.

## Projection handlers

Annotate a public method with `#[ProjectionHandler]` and type its first parameter with the
event class marked `#[Event]`. The runtime passes the deserialized payload. To access
metadata, declare a non-nullable, non-variadic second `array` parameter passed by value, as in
`onAccountCredited(AccountCredited $event, array $metadata)`. The projection definition
validates the signature, including during Symfony container compilation.

A second parameter typed `Ultra\EventStore\Event` receives the envelope instead.
For example, `onAccountCredited(AccountCredited $event, Event $envelope)` can read
`$envelope->occurredAt` during replay.

Workers pass the `Event::$metadata` array loaded from the EventStore. See the
[event metadata contract](../event-sourcing/event-store.md#event-metadata) for the default
value and the responsibilities of direct append callers.

## Transactional append integration

[ProjectingEventStore](../../src/Projection/Runtime/ProjectingEventStore.php) is the
single append integration, replacing the activity-only decorator. The composition is:

```text
Direct application -> ProjectingEventStore -> persistent EventStore
Buffered application -> EventStoreUnitOfWork -> ProjectingEventStore -> persistent EventStore
```

The decorator uses event types and partition identifiers to determine which works to
invalidate. For matching work it opens or joins the source transaction, resolves the
affected segments, then persists events and records invalidations. Use the same connection
for the journal and refresh store. An invalidation failure rolls back the append and marks
a joined DBAL transaction rollback-only. Appends that require no invalidation use the
underlying event store’s append path.

## Projection-owned persistence

[ProjectionRuntime::applyBatch()](../../src/Projection/Runtime/ProjectionRuntime.php)
applies one batch loaded by a worker. It calls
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
Configure the projection's repository with its dedicated buffer. Commands can use a separate
read interface for the projected data.

A projection can opt into [single-writer mapped row sets](../stored-state/mapped-table.md#single-writer-mode)
when its deployment serializes writes to the table, including replay and worker takeover.
Workers serialize batches within each work. After a split, workers can process different segments concurrently.

PostgreSQL participants must use the transaction's connection. Symfony checks the built-in PostgreSQL
adapters' direct connection references. Custom factories and supplied instances must use the same connection.
The [Symfony event sourcing example](../../examples/symfony-event-sourcing/README.md) exercises a
repository and a transactional projection buffer.

## Rebuilding and replacing projections

Create new read-model tables through a migration and give the replacement a distinct ID
(for example `order_summary_v2`). Register it and drain its refresh family. The projection
versions have independent checkpoints. Keep readers on the old model until the replacement
catches up before switching traffic.

## Storage and deployment

```yaml
ultra:
    projection:
        postgres:
            table_prefix: reporting_
```

The prefix identifies the namespace of the projection families. Keep it stable. Apply the
CacheRefresh schema before deploying writers. For upgrades from a release with synchronous
projections, rebuild their replacements in fresh tables from the journal. The old checkpoint
only records the history processed before activation. Follow the
[CacheRefresh migration steps](../cache-refresh/README.md#removing-live-refresh-storage)
before starting the new workers.

## In-memory execution

`InMemoryProjectionImplementation` uses the session’s in-memory work store. Call `ultra.projection.refresh.consumer`’s `processOne()` or `drain()` to run scheduled batches. Sharing an `InMemoryStorage` preserves cursors and pending work across container reboots in the same process. See the [test profile](../testing/in-memory.md#running-projection-workers).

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

[Batch atomicity](../../src/Projection/Tests/BatchAtomicityTest.php) covers private persistence, rollback and retries.
[PostgreSQL replay](../../src/Projection/Tests/PostgresProjectionRefreshTest.php) covers deferred execution,
late commits and worker restarts. [Segment topology](../../src/Projection/Tests/SegmentTopologyTest.php) covers
replacement, concurrent workers and producer routing.

## Asynchronous projection benchmarks

The [segment benchmark](../../src/Projection/Tests/Benchmark/async.php) targets historical checkouts with the segment coordinator. Select an earlier checkout with its `--checkout` option.

The [queue comparison](../../src/Projection/Tests/Benchmark/queue-comparison.php) runs the same inventory workload against either the last Coordination implementation (`b7d7ab1e`) or CacheRefresh. Pass a checkout with its own installed dependencies and a scenario. Add `--trace` to count database calls by phase, including transaction commands. Both use a single worker, three initialized projections with one segment each, the query-streams event store and 32-event refresh pages. The runner uses the worker API of the selected checkout. Each invocation creates and drops its own schema in the test database selected by `ULTRA_TEST_POSTGRES_DSN`.

```sh
php src/Projection/Tests/Benchmark/queue-comparison.php /path/to/coordination backlog
php src/Projection/Tests/Benchmark/queue-comparison.php . backlog
```

- `backlog` appends 512 events in batches of 16, then drains available work.
- `sparse` appends 64 individual events and drains after each append.
- `unmatched` appends 512 events handled by no projection in batches of 16, then drains once.

The mixed scenarios include 25% unmatched events. Each sample checks all three read models outside the timed sections and reports cumulative producer time, drain time (including idle checks) and the count of messages or refresh batches processed as JSON. Warm up each scenario and checkout once, then alternate checkout order over repeated samples.
