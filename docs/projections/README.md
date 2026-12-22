# Projection

A projection materializes EventStore history through a [CacheRefresh work](../cache-refresh/README.md). Projection owns event routing, ordered application and the serialized EventStore checkpoint. CacheRefresh stores that checkpoint and owns pending refresh requests and batch exclusion. PostgreSQL and in-memory deployments use the same projection runtime.

Choose [partition ordering](#partition-ordering) before declaring the projection.
For freshness at commit, use [synchronous refresh](#synchronous-projections).
For eventual updates, [register and run a worker](#postgresql-asynchronous-projections).
To change an existing view, follow [replacement](#rebuilding-and-replacing-projections).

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

### Default projection mode

The default is asynchronous. A projection that omits `synchronous` inherits the configured
mode. An explicit `synchronous: true` or `synchronous: false` on the projection takes
precedence.

To make projections synchronous by default only in Symfony tests, add
`config/packages/test/ultra.yaml`:

```yaml
ultra:
    projection:
        default_mode: synchronous
```

The setting applies to both the PostgreSQL and in-memory backends. Assertions on a
partition touched by an append can read the projection after the application flush.
A worker still handles preloaded history and consolidates traversal checkpoints.

When assembling a standalone Symfony `ContainerBuilder` with `ProjectionExtension`,
set `ProjectionExtension::DEFAULT_MODE_PARAMETER` to `'synchronous'` before compilation.

## PostgreSQL asynchronous projections

1. [Install the schemas](#storage-and-deployment) before starting producers or workers.
   Symfony includes the CacheRefresh fragment for PostgreSQL projection storage.
   Use empty read-model tables for a new projection.
2. Register the projection. The first matching append schedules initial traversal and
   one targeted refresh per distinct partition. To replay existing history before
   another append, pass the name declared in `#[Projection]`. For the example above, run

```bash
bin/console ultra:projection:register account_balance
```

Registration returns after commit. Repeating it preserves the read model and cursor.
Each projection has one work in the family named by the projection, with key `[]`.
Each tag is the exact partition identifier. Use the declared projection name in a
cache family’s [`dependsOn` list](../cache-refresh/README.md#build-aggregates-after-a-backfill)
to wait for the first replay to complete, including every continuation page.

### Run and verify replay

1. Run `bin/console ultra:cache-refresh:drain` for available batches or append the
   declared projection name to restrict the worker to one family.
2. Check the read model and [checkpoint](#partition-and-traversal-checkpoints).
   Each batch commits the applied events and checkpoint together. A restarted
   [worker](../cache-refresh/README.md#worker-and-recovery) resumes there.

Standalone callers can use `PostgresProjectionImplementation::createRefresh()` with the
persistent EventStore and catalog. See [integration tests](../../src/Projection/Tests/PostgresProjectionRefreshTest.php).

### Freshness and concurrency

To return a view that includes a command's events, use
[CacheRefresh receipts](../cache-refresh/README.md#waiting-for-your-own-writes).
A projection receipt waits for its targeted partitions. The worker can satisfy it
while the rest of the rebuild is pending. Pass the projection's declared name.

One worker at a time advances a projection, including its targeted batches.
Workers can process different projections concurrently. Synchronous appends
coordinate with replay through partition locks. Both paths use the
[CacheRefresh executor](../cache-refresh/README.md#incremental-refresh-by-tag).
Each partition ID identifies a scope within the projection’s single work.

## Projection handlers

Annotate a public method with `#[ProjectionHandler]` and type its first parameter with the
event class marked `#[Event]`. The runtime passes the deserialized payload. To access
metadata, declare a non-nullable, non-variadic second `array` parameter passed by value, as in
`onAccountCredited(AccountCredited $event, array $metadata)`. The projection definition
validates the signature, including during Symfony container compilation.

A second parameter typed `Ultra\EventStore\Event` receives the envelope instead.
For example, `onAccountCredited(AccountCredited $event, Event $envelope)` can read
`$envelope->occurredAt` during replay.

For the journal sequence and envelope together, declare `Ultra\Projection\ProjectionEvent`
as the second parameter. Only handlers that request it allocate this object.

```php
#[ProjectionHandler]
public function onAccountCredited(AccountCredited $event, ProjectionEvent $record): void
{
    $this->credits->insert($event, $record->sequence, $record->envelope->occurredAt);
}
```

The sequence is the positive integer assigned by the journal. Filtering can leave gaps,
and targeted replay can deliver a later sequence before an earlier one in another
partition. Use the projection checkpoint to track replay progress.

Synchronous and asynchronous replay supply the sequence automatically. When calling
the runtime directly, use `apply($event, sequence: $sequence)` or
`applyBatch([$sequence => $event], keyedBySequence: true)`. A handler requesting
`ProjectionEvent` fails if the caller omits the sequence. Ordinary batch offsets are ignored.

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

Symfony compiles an index from each event type to the projections that handle it and
their partition dimensions. A manually assembled `ProjectionCatalog` maintains the same
index when you add or replace a runtime. On append, the decorator collects distinct
partitions for matching events and checks which projections are enabled. In a compiled
container, routing resolves only those definitions. Asynchronous projections can wait
until replay to instantiate their handlers.

For matching work the decorator opens or joins the source transaction, registers any
missing works, locks the affected partition tags and then persists events. It records tagged invalidations
for asynchronous projections and applies synchronous projections during the same transaction.
Use the same connection for the journal and refresh store. A failure rolls back the append and marks
a joined DBAL transaction rollback-only. Appends that require no invalidation use the
underlying event store’s append path.

## Projection persistence

The worker opens a transaction for each batch and commits the read model and checkpoint
together. [ProjectionRuntime::applyBatch()](../../src/Projection/Runtime/ProjectionRuntime.php)
applies each event and calls the optional `ProjectionFlush` hook. Projection handlers must
avoid appending domain events or performing irreversible external effects.

Handlers can write SQL directly on the transaction's connection. The PostgreSQL worker uses the shared
`DbalUnitOfWork`. For buffered writes, [UnitOfWorkExtension](../transactions/symfony.md)
registers participants in that unit of work. During an [ordered flush](../transactions/README.md#priority),
the event store locks partitions and enqueues replay. The final refresh participant
runs synchronous calculations after source writes and persists their buffered
changes before resolving downstream invalidations.

A worker starts a fresh scope in its existing transaction. Run it outside application work
with clean buffers. The unit of work flushes before the checkpoint commits and clears the shared
participants on success or failure.

When a projection persists a copy of personal data, follow the
[copy and erasure rules](../personal-data/README.md#copies-and-projections) on every write
path, including rebuilds. A worker can resolve a whole page for copying at projection flush.

In standalone code, pass `unitOfWork: $unitOfWork` to `ProjectionRuntime`
to enroll buffered writes. Include the projection itself as a participant if it buffers
its own changes. Without a unit of work, the runtime only invokes handlers and the optional hook.

### Mapped row sets in Symfony

Add [`attributes: [new BatchedRowMapping()]`](../stored-state/mapped-table.md#compile-row-sets-from-schema)
to the `account_balance` table. Inject the shared `BatchedRowSet` by table ID into the projection or its repository.

Use the EventStore history as the source for replay. A projection can read its own read
model while applying events. Reserve writes to that model for the projection and use a
separate read interface for application queries.

Batched row sets group independent writes automatically. Different partitions can be written
concurrently by synchronous appends. If partitions share totals or owner collections, coordinate
[concurrent projection writes](../stored-state/mapped-table.md#concurrent-projection-writes)
across workers, replay and worker takeover.

PostgreSQL participants must use the worker's connection. Symfony checks direct connection
references on the built-in PostgreSQL adapters. Custom factories and supplied instances must
use the same connection. The [Symfony event sourcing example](../../examples/symfony-event-sourcing/README.md)
exercises a repository and a transactional projection buffer.

## Rebuilding and replacing projections

1. Migrate empty read-model tables and declare a distinct ID such as `order_summary_v2`.
2. [Register and drain](#postgresql-asynchronous-projections) the replacement while readers use the old model.
3. Switch readers once the new model has caught up. Check traversal and outstanding
   targeted corrections separately. A [receipt](#freshness-and-concurrency) can finish during a rebuild.

## Synchronous projections

Set `#[Projection(name: 'account_balance', partitionBy: 'accountId', synchronous: true)]`
to refresh touched partitions inside the append transaction. The standard Symfony
application flush locks partitions before persisting events, then runs replay after
all source participants have flushed. A direct append finishes replay before it
returns. Both use [the same queue](../cache-refresh/README.md#refresh-after-source-writes)
and make the result visible inside the source transaction. Other
transactions see the result after commit. Synchronous appends schedule traversal for
checkpoint consolidation. The synchronous family adds no pending work to a freshness
receipt captured around the append.

This mode works while the traversal is still at zero. The first refresh of a partition
can replay its entire history in the append transaction. Choose it for projections
whose callers need the resulting view at commit. Under Symfony, use the projection
mapped tables described above or write SQL directly on the transaction's connection.
Synchronous and asynchronous handlers must keep their writes within the partition
identified by the event.

## Partition and traversal checkpoints

A targeted refresh resumes from both the projection's published checkpoint and any local
checkpoint for that partition. The runtime submits one [stream read](../event-sourcing/event-store.md#reading-multiple-streams)
per locked partition. Each read uses its own merged checkpoint, including gaps.
Partitions can share a query regardless of the distance between their cursors.

Each round combines the returned events in journal order for one handler
flush. Only partitions with more events participate in the next round.
Each partition advances through its own events. Across rounds, rely on
ordering within a partition and keep handlers independent of flush boundaries.
Custom EventStore adapters must supply persisted sequences for targeted and traversal pages.

Projection traversals read up to 1,024 events per page by default in memory and on
PostgreSQL. For smaller transactions with heavy handlers or large payloads, pass
a smaller `batchSize` to `PostgresProjectionImplementation::createRefresh()`.
This setting is independent of the number of tags in a CacheRefresh batch and
the page size of targeted reads.

The traversal worker loads a journal page once, then uses its persisted
sequences to exclude events already applied by targeted refresh. It commits the page's
effects and the new traversal checkpoint together. When it visits a partition whose
local checkpoint is covered by the traversal, it can remove that local checkpoint.

The [append benchmark](../../src/Projection/Tests/Benchmark/partition-append.php)
times one append through commit with 1,000 historical events in the target partition.
It compares a zero traversal cursor with a cursor consolidated by the worker. Extra
events belong to 16 other partitions. The script resets
the probe append outside the measured interval and reports p50 and p95 after warmup,
along with the duration of the full build.

```sh
php src/Projection/Tests/Benchmark/partition-append.php query-streams 100000 31
```

## Storage and deployment

Choose projection names that are unique among all projections and cache families
sharing refresh storage. Install the [CacheRefresh schema](../cache-refresh/README.md#postgresql-setup)
and the [EventStore schema](../event-sourcing/postgres.md#schema-migrations).
Use fresh tables for this format. See [rebuilding](#rebuilding-and-replacing-projections)
for a new read model over existing history.

## In-memory execution

`InMemoryProjectionImplementation` uses the session’s in-memory work store. With a SQL event store, the application unit of work starts the shared in-memory transaction before SQL writes so a rollback also discards pending refresh requests. Call `ultra.projection.refresh.consumer`’s `processOne()` or `drain()` to run scheduled batches. Pass a projection name or cache family to either method to restrict execution, for example during a [two-pass backfill](../cache-refresh/README.md#build-aggregates-after-a-backfill). Sharing an `InMemoryStorage` preserves cursors and pending work across container reboots in the same process. See the [test profile](../testing/in-memory.md#running-projection-workers).

## Partition ordering

For worker execution, the partition dimension declares which events require ordered processing. Events
sharing the same value of that dimension are processed in event-store order;
there is no processing-order guarantee across different partition values.
Projection authors must choose a dimension that covers their ordering dependencies.
Without handlers, both traversal and targeted reads return an empty query and skip journal SQL.
Traversal queries the journal by handled event types alone. Each page can include historical
events missing the partition identifier. The worker skips them before locking partitions and
advances the traversal checkpoint even when the entire page is skipped. Targeted refreshes
still query the exact partition identifier.

For the rationale behind metadata-driven handler dispatch, see [ADR 0002](../adr/0002-prefer-compiled-runtime-code.md).

## Guarantee suites

[Batch atomicity](../../src/Projection/Tests/BatchAtomicityTest.php) covers buffered persistence, rollback and retries.
[Mapped projection persistence](../../src/Projection/Tests/MappedProjectionPersistenceTest.php) covers
shared application and projection writes, connection validation, and retry after a failed flush in both modes.
[PostgreSQL replay](../../src/Projection/Tests/PostgresProjectionRefreshTest.php) covers deferred execution,
late commits and worker restarts. [Projection work](../../src/Projection/Tests/ProjectionWorkTest.php) covers
family isolation, partition routing and idempotent registration.
[CacheFamilyIntegrationTest](../../src/Projection/Tests/CacheFamilyIntegrationTest.php) covers typed dependencies, mode overrides, buffer reuse and worker restart.

## Asynchronous projection benchmarks

Use the [direct Docker network](../development.md#direct-postgresql-benchmarks)
for reference measurements. See the [independent cursor comparison](../research/cache-refresh-projections.md#independent-cursors).

The [concurrent replay benchmark](../../src/Projection/Tests/Benchmark/concurrent-replay.php)
measures synchronous append latency while a worker rebuilds the same partitions.
Pass `. --trace` to count producer calls during the 64 measured appends
on the current checkout. The count excludes setup, worker calls and verification.
See the [protocol and results](../research/cache-refresh-projections.md#concurrent-replay-measurements).

The [segment benchmark](../../src/Projection/Tests/Benchmark/async.php) targets historical checkouts with the segment coordinator. Select an earlier checkout with its `--checkout` option.

The [queue comparison](../../src/Projection/Tests/Benchmark/queue-comparison.php) runs the same inventory workload against either the last Coordination implementation (`b7d7ab1e`) or CacheRefresh. Pass a checkout with its own installed dependencies and a scenario. Add `--trace` to count database calls by phase, including transaction commands. Both use a single worker, three initialized projections, the query-streams event store and 32-event refresh pages. The runner uses the worker API of the selected checkout. Each invocation creates and drops its own schema in the test database selected by `ULTRA_TEST_POSTGRES_DSN`.

```sh
php src/Projection/Tests/Benchmark/queue-comparison.php /path/to/coordination backlog
php src/Projection/Tests/Benchmark/queue-comparison.php . backlog
```

- `backlog` appends 512 events in batches of 16, then drains available work.
- `sparse` appends 64 individual events and drains after each append.
- `unmatched` appends 512 events handled by no projection in batches of 16, then drains once.

The mixed scenarios include 25% unmatched events. Each sample checks all three read models outside the timed sections and reports cumulative producer time, drain time (including idle checks) and the count of messages or refresh batches processed as JSON. Warm up each scenario and checkout once, then alternate checkout order over repeated samples.
