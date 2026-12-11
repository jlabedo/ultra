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

With `PostgresProjectionImplementation`, each projection starts with one [CacheRefresh work](../cache-refresh/README.md) covering buckets 0–255. An asynchronous append sends one invalidation per distinct partition it touches. The tag is the exact partition identifier. Its hash selects the segment. The first matching append registers the work and schedules both the targeted refresh and the initial traversal. To start from existing history before another append, run:

```bash
bin/console ultra:projection:register <projection-id>
```

Registration records the initial replay request and returns after commit. Repeating it preserves the read model and cursor. Run the [CacheRefresh worker](../cache-refresh/README.md#worker-and-recovery) when the application wants to advance replay. Each batch reads from the persistent EventStore, applies and flushes through `ProjectionRuntime`, and commits the complete serialized checkpoint, including gaps. A restarted worker resumes from the committed checkpoint.

In Symfony, run `bin/console ultra:cache-refresh:drain` to process available batches and exit. To process a single projection, pass the name declared in its `#[Projection]` attribute, for example `bin/console ultra:cache-refresh:drain orders`. See [CacheRefresh setup](../cache-refresh/README.md#postgresql-setup) for application scheduling and staged deployment.

Symfony includes the CacheRefresh schema fragment for PostgreSQL projection storage. Apply the migration before using the producer or worker. Standalone callers can use `PostgresProjectionImplementation::createRefresh()` with the persistent EventStore and the catalog. See the [integration tests](../../src/Projection/Tests/PostgresProjectionRefreshTest.php).

A newly registered work starts at the beginning of the journal. Existing populated read models with legacy segment checkpoints require an explicit migration or a fresh read model rebuilt from history. Disable the former projection workers before changing ownership.

To return a view that includes a command's events, use
[CacheRefresh receipts](../cache-refresh/README.md#waiting-for-your-own-writes).
A projection receipt waits for its targeted partitions. The worker can satisfy it
while the rest of the rebuild is pending. Pass the projection's declared name.

### Manual split and merge

```bash
bin/console ultra:projection:segments split orders 0 255
bin/console ultra:projection:segments merge orders 0 255
```

Split takes the exact inclusive bounds of an existing segment and divides it at its midpoint. Merge takes the inclusive bounds of two or more adjacent segments. Writers take a shared transaction lock per affected projection before routing. A topology change takes its exclusive counterpart and waits for active batches on the retiring works. Replacement works and their initial requests commit together. Pending tagged requests keep their receipts and retry information and move to the successor selected by the tag's bucket. Local partition checkpoints are shared within the family and keep their identities.

Each projection uses its declared name as its CacheRefresh family. The projection `orders` starts with work key `0-255` in family `orders`. A split replaces this work with `0-127` and `128-255` in the same family. Producers look up the exact families affected by the append and route each bucket to its range. Each family has a handler bound to its projection.

Each child inherits the complete checkpoints for its range. A merged work keeps its former ranges and their individual checkpoints inside one cursor. Each batch visits ranges in rotation within its event budget. Adjacent ranges with identical checkpoints can be read together. Run multiple PostgreSQL workers against the family to rebuild independent segments in parallel.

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
affected segments, locks the affected partition tags and then persists events. It records tagged invalidations
for asynchronous projections and applies synchronous projections during the same transaction.
Use the same connection for the journal and refresh store. A failure rolls back the append and marks
a joined DBAL transaction rollback-only. Appends that require no invalidation use the
underlying event store’s append path.

## Projection persistence

The worker opens a transaction for each batch and commits the read model and checkpoint
together. [ProjectionRuntime::applyBatch()](../../src/Projection/Runtime/ProjectionRuntime.php)
applies each event and calls the optional `ProjectionFlush` hook. Projection handlers must
avoid appending domain events or performing irreversible external effects.

Handlers can write SQL through the worker's connection or buffer writes through the
unit of work named `projection`. When UnitOfWork is installed, [`ProjectionExtension`](../../src/Projection/Runtime/Bundle/ProjectionExtension.php)
adds the compiler pass that wires this unit of work to synchronous and asynchronous batches.

The compiler pass uses an empty unit of work if no service named `projection` is configured.
It keeps that service outside the application's default composite. After the handlers
and optional hook run, the projection runner flushes pending writes in the current
transaction and clears the unit of work on success or failure.

Standalone callers can pass a `TransactionalUnitOfWorkRunner` to `ProjectionRuntime` for buffered
repositories. If the projection itself implements `UnitOfWork`, the runtime can manage it directly.

### Mapped row sets in Symfony

Declare write buffers with [`#[MapTable]`](../stored-state/mapped-table.md#compile-row-sets-from-schema)
using `unitOfWork: 'projection'`. Inject the row set by service ID into the projection or its
repository as usual.

```php
#[MapTable('account_balance', unitOfWork: 'projection')]
```

MappedTable creates a named coordinator from these mappings. The projection runner
reuses that coordinator and clears its buffers after each batch.

Use the EventStore history as the source for replay. A projection can read its own read
model while applying events. Reserve writes to that model for the projection and use a
separate read interface for application queries.

A projection can opt into [single-writer mapped row sets](../stored-state/mapped-table.md#single-writer-mode)
when its deployment serializes writes to the table, including replay and worker takeover.
Workers serialize batches within each work. After a split, workers can process different segments concurrently.

PostgreSQL participants must use the worker's connection. Symfony checks direct connection
references on the built-in PostgreSQL adapters. Custom factories and supplied instances must
use the same connection. The [Symfony event sourcing example](../../examples/symfony-event-sourcing/README.md)
exercises a repository and a transactional projection buffer.

## Rebuilding and replacing projections

Create new read-model tables through a migration and give the replacement a distinct ID
(for example `order_summary_v2`). Register it and drain its refresh family. The projection
versions have independent checkpoints. Keep readers on the old model until the replacement
catches up before switching traffic.

## Synchronous projections

Set `#[Projection(name: 'account_balance', partitionBy: 'accountId', synchronous: true)]`
to refresh touched partitions inside the append transaction. After the application
flushes buffered events, its transaction can read the fresh projection. Other
transactions see the result after commit. Synchronous appends schedule traversal for
checkpoint consolidation. The synchronous family adds no pending work to a freshness
receipt captured around the append.

This mode works while the traversal is still at zero. The first refresh of a partition
can replay its entire history in the append transaction. Choose it for projections
whose callers need the resulting view at commit. Under Symfony, use the projection
mapped tables described above or write SQL directly on the transaction's connection.
A projection can also implement `UnitOfWork` for its own buffers. Standalone callers can
supply a dedicated runner with projection-owned participants.
Synchronous and asynchronous handlers must keep their writes within the partition
identified by the event.

## Partition and traversal checkpoints

A targeted refresh resumes from both the segment's published checkpoint and any local
checkpoint for that partition. It reads the exact identifier and uses the event store's
default page size. The traversal worker loads a segment page once, then uses its persisted
sequences to exclude events already applied by targeted refresh. It commits the page's
effects and the new traversal checkpoint together. When it visits a partition whose
local checkpoint is covered by the traversal, it can remove that local checkpoint.

The [append benchmark](../../src/Projection/Tests/Benchmark/partition-append.php)
times one append through commit with 1,000 historical events in the target partition.
It compares a zero traversal cursor with a cursor consolidated by the worker. Extra
events belong to 16 other partitions that hash to the target bucket. The script resets
the probe append outside the measured interval and reports p50 and p95 after warmup,
along with the duration of the full build.

```sh
php src/Projection/Tests/Benchmark/partition-append.php query-streams 100000 31
```

## Storage and deployment

Choose projection names that are unique among all projections and application CacheRefresh
families sharing the same refresh storage. Generate and apply the CacheRefresh schema
migration for `cache_refresh_tag_cursor` before deploying writers. Upgrade producers and
workers together because workers must understand projection tags. The existing asynchronous
backend's work IDs, segment cursors, and read models can be retained. When upgrading from
the historical synchronous backend with an explicit live phase, rebuild those projections
in fresh tables. Its checkpoints only describe the history processed before activation. Follow the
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

[Batch atomicity](../../src/Projection/Tests/BatchAtomicityTest.php) covers buffered persistence, rollback and retries.
[Mapped projection persistence](../../src/Projection/Tests/MappedProjectionPersistenceTest.php) covers
named coordinator isolation, connection validation, and retry after a failed flush in both modes.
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
