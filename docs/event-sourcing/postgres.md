# Event Store Postgres

PostgreSQL implementations of `Ultra\EventStore\EventStore`. Both require PostgreSQL 18 or later.

## Implementations

- **PostgresEventStoreHStore** – Stores events in one `events` table and evaluates queries directly from the persisted `hstore` domain identifiers.
- **PostgresEventStoreQueryStreams** – Stores events once and also indexes one row per domain identifier in `event_domain_ids` for relational query replay.

Both implement the [same read and append contract](event-store.md#eventstore-interface).
Compare [query costs](#choosing-an-implementation) before selecting a backend.
For a new deployment, install the matching [schema](#schema-migrations).

The events table uses a `sequence BIGINT` identity primary key and an explicit `xid XID8` capture column.

### Choose a connection

Install `ultra/event-store-postgres` and an [Ultra DBAL adapter](../dbal/README.md#choose-a-connection).
Both storage variants take `Ultra\Dbal\Connection` as their first constructor argument.
When migrating an existing call, remove the unused `logger` argument. The optional
`lockStrategy` now follows `tablePrefix`. For a standalone journal, install `ultra/dbal-postgres` and use the native driver directly.

```php
$db = new Ultra\Dbal_Postgres\Connection(new Ultra\Postgres\Connection($dsn));
$store = new Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams($db, 'journal_');
```

For an existing Doctrine session, install `ultra/dbal-doctrine` and use
`$db = new Ultra\Dbal_Doctrine\Connection($doctrine)`. To keep Doctrine transaction ownership
and enable native pipelining, [borrow the Ultra driver's session](../dbal/README.md#choose-a-connection).
Use the same session for the journal, Mapped Table and projection worker. Selecting an adapter
does not change the stored events, indexes or checkpoint format.

### Transactional checkpoints

Sequence allocation and commit order can differ. An earlier transaction can append
on both sides of another writer's uncommitted event. While that writer is still open,
a reader may see sequences 1 and 3. It must return 2 once on catch-up after commit,
while replay to the original checkpoint still returns only 1 and 3.

In this example, the transaction holding sequence 2 has ID 763. The first
checkpoint can have the following form.

```json
{"snapshots":[{"through":3,"xmax":763,"inProgress":[],"own":null}]}
```

Each captured prefix records its sequence boundary and visibility from the
same statement's `pg_current_snapshot()`. Below `xmax`, transactions outside the
`inProgress` list were complete. The reader also sees its own writes, identified
by `own` from `pg_current_xact_id_if_assigned()`. The journal records top-level transaction
IDs. The store can search both the ordered sequence tail and transactions missing
from the prefix using the `(xid, sequence)` index. Late events are delivered on a subsequent
read and do not reorder earlier deliveries.

A partial page of late commits can stop below a previous prefix. The checkpoint
retains both observations until one covers the other. Bounded replay restricts
the saved observations to the page boundary. Optimistic append checks use the
same unseen-event predicate as catch-up.

For [multi-stream reads](event-store.md#reading-multiple-streams), both stores use one
statement when each input has one exact identifier on the same dimension, identical
event type filters and at most one snapshot, subject to the PostgreSQL parameter limit.
QueryStreams also accepts additional exact identifiers shared by all inputs when
one dimension varies. For example, ten product streams in the same organization can
share the statement while retaining independent checkpoints, page limits and result keys.

Nearby cursors share a scan for late commits. A large gap between cursors can split
the scan into independent queries combined with `UNION ALL` under the same snapshot.
QueryStreams applies the common identifiers to both late commits and the ordered
identifier index scan before limiting each page. HStore uses containment on the journal.
Mixed query shapes and compound snapshots use `UNION ALL` in groups of up to 256
reads, split earlier if needed for the parameter limit.

**Upgrade**. Generate and apply the schema migration adding the journal's
`(xid, sequence)` index. The old serialized checkpoint format is rejected. Rebuild derived
state and its cursors together from the beginning of the journal before resuming
consumers. A previous sequence position cannot recover events skipped by older readers.

Both variants persist the occurrence time supplied by the event in a required `occurred_at timestamptz` column.

Both variants store non-null `message_id`, `correlation_id` and `causation_id` metadata in
nullable PostgreSQL `uuid` columns. Pass UUID strings for these keys. Reads return the
canonical lowercase, hyphenated representation. Other metadata stays in JSONB, including
explicit null entries. An empty remainder is stored as SQL NULL. Events written before the
columns were added still expose their original JSONB metadata after the schema migration.
Adding the columns does not reclaim space from historical rows.

## Schema migrations

Declare the installation under `ultra.event_store.postgres` in `config/packages/ultra.yaml`:

```yaml
ultra:
    event_store:
        postgres:
            variant: query-streams
            table_prefix: journal_
            lock_strategy: bucket
```

The bundle configures `EventStore` and its schema provider from this block. Both services receive the
same prefix and strategy. The default `connection` service ID is `Ultra\Dbal\Connection`.
Register the [shared adapter](../stored-state/symfony.md#adapter-and-transaction-connection)
once in `config/services.yaml`. For example, with DoctrineBundle and `ultra/dbal-doctrine` use

```yaml
services:
    Ultra\Dbal\Connection:
        class: Ultra\Dbal_Doctrine\Connection
        arguments: ['@doctrine.dbal.default_connection']
```

A custom `connection` must also name an Ultra DBAL service. [Schema commands](../schema/README.md#apply-from-symfony)
use `Ultra\Dbal\Connection` by default and accept a separate `ultra.schema.connection` service ID.
With the `postgres` block present, `variant` defaults to `query-streams`.
Set `variant: hstore` explicitly to use HStore. The prefix defaults to `event_store_` and the strategy
defaults to `bucket` for both Symfony and standalone stores and schemas.
Use an unqualified prefix and select the target PostgreSQL schema through `search_path` when applying the migration.

Run the [Schema migration command](../schema/README.md#from-symfony) to generate SQL without opening
the connection. For an Event Store wired manually, register its schema method as a separate
[Schema contribution](../schema/README.md#symfony-discovery).

HStore requires `hstore` and `btree_gin` before its tables and GIN index can be created. The migration
emits idempotent extension creation. The server must have the extensions available and the deployment
role must be able to install them, or an operator can preinstall them. QueryStreams adds
`event_domain_ids` and uses PostgreSQL's built-in `jsonb` type. Both variants include the configured
lock strategy's function. The table and function definitions also supply the standalone creation scripts.

Set `lock_strategy` to a service ID to use a custom strategy that implements `SchemaLockStrategy`
and declares its functions for migration generation. Its `acquire()` method receives
`Ultra\Dbal\Pipeline`. Submit lock commands through that pipeline. Await a result if it
determines which lock to request next.

If an existing installation relied on the previous default, set
`lock_strategy: shared-exclusive` to keep it. To switch to `bucket`, pause all writers, let pending
transactions finish, apply the schema migration that installs the prefixed `acquire_multi_xact`
function, then restart all writers with the same strategy. The two strategies use different lock keys.
Plan a data migration when changing storage variants. The integration is exercised by
[PostgresEventStoreSchemaTest](../../src/EventSourcing/Tests/PostgresEventStoreSchemaTest.php).

## Concurrency Model

`append()` is responsible for:

1. Passing the append conditions and appended events to the configured lock strategy.
2. Letting the lock strategy resolve the read-side and write-side advisory-lock namespaces it needs.
3. Acquiring advisory locks in deterministic order.
4. Validating every append condition checkpoint under those locks, in batches of up to 256 conditions
   subject to the PostgreSQL bind parameter limit.
5. Inserting the events once.

With no append conditions, both built-in strategies acquire locks and insert the
ordered event batch in one SQL statement. The lock function supplies one row to
the insert, so it runs before the journal assigns sequences. QueryStreams also
writes the identifier rows in this statement. Custom lock strategies can keep
using a separate acquisition statement.

One guarded append can protect multiple stream snapshots at once.

Each batch checks whether the streams contain an event beyond their checkpoints, including events that
have become visible in an open checkpoint gap. The check returns the first stale condition in caller order.
It runs in a separate statement after lock acquisition so `READ COMMITTED` takes a fresh snapshot after
any wait for the locks. The check reads no event payloads.

The native adapter can send the lock and first check in one pipeline group. PostgreSQL
executes them in order. Doctrine runs them sequentially. Both adapters wait for each batch
before checking another. A conflict raises `Ultra\EventStore\Exception\ConcurrencyException`
before the insert runs, so it consumes no journal sequence. A failed SQL command raises
`Ultra\Dbal\DatabaseException` with its SQLSTATE and underlying driver error.

The configured `LockStrategy` determines which lock function the Event Store calls:

- `shared-exclusive` takes shared advisory locks for read namespaces and exclusive advisory locks for write namespaces.
- `bucket` uses separate read/write buckets per namespace. Same-bucket operations can run together, so unguarded writes to the same namespace can overlap, while guarded read/write conflicts still serialize.

For `bucket`, a namespace used on both sides of an append excludes both existing readers and writers.
One-sided operations on the same side remain compatible. PHP deduplicates and orders numeric lock pairs
before acquisition; all retained locks last until the surrounding transaction ends.

The current strategies support typed and untyped query branches with any number of domain identifiers. Untyped
branches use a wildcard event-type namespace, and writes lock every non-empty domain-identifier subset for both
the concrete event type and the wildcard. Global queries such as `StreamQuery::all()` are read-only; creating an
append condition for one is rejected before a lock strategy is involved.

## Transactions

Both implementations join an existing transaction when one is active.
For standalone appends, PostgreSQL provides the implicit transaction for a
single statement. The store manages an explicit transaction when acquisition,
validation and insertion require separate statements.

A failed standalone guarded append rolls back its transaction. When the transaction
belongs to the caller, a stale condition leaves it open and usable. Locks remain held
until that transaction ends. A PostgreSQL error can leave the transaction aborted and
requires rollback. `Ultra\EventStore\EventStoreUnitOfWork::flush()` submits one inner append.

## Choosing an Implementation

Start with `PostgresEventStoreQueryStreams` for aggregate reads and targeted
projection refresh. Its primary key on `(identifier_name, identifier_value, sequence)`
supports ordered reads from independent cursors without per-dimension indexes.
The extra identifier rows and indexes increase storage and write costs.

Consider `PostgresEventStoreHStore` for compact storage, write-heavy workloads or
predominantly global replay. Its GIN index supports containment. Ordered reads
of sparse streams can still scan intervening journal rows. Benchmark representative
identifier distributions and cursor distances before choosing.

Both implementations filter by identifier presence before pagination for
`StreamQuery::forDimension()`. HStore checks the value at the requested key.
QueryStreams checks for an identifier row with the requested name and sequence.

The `bucket` lock strategy for optimistic writes is independent of projection routing.
QueryStreams indexes domain identifiers directly.

### Common identifiers in QueryStreams

For one `StreamQuery::anyOf()` with the same event types and exact identifier names
in every branch, QueryStreams can factor out the shared identifiers when one
dimension varies. It binds that dimension's values as one PostgreSQL text array
with `ANY`. A query for `(organization A, product 1)` or `(organization A, product 2)`
checks the organization once and accepts either product. This applies to replay
and optimistic append checks. Locks still protect the original branches.

When multiple dimensions vary, the store keeps the original combinations.
For example, asking for `(A, 1)` or `(B, 2)` must never include `(A, 2)`.
Branches with different type filters or identifier presence tests also keep
their own predicates. These optimizations require no schema change and apply
equally to [scoped states](states.md#scope-tags) and direct event-store queries.

## Benchmarks

[PostgresEventStoreBench](../../src/EventSourcing/Tests/Benchmark/PostgresEventStoreBench.php) exercises the public
EventStore API against a real database, with both implementations and both lock strategies.
Use [benchmark tooling](../development.md#benchmarks) to run and compare results, and the
[test connection setup](../development.md#tests) to select the database or driver.

| Subject | One timed revolution |
| --- | --- |
| `benchReadPage` | Load the first page of hot/warm subscriptions, course lifecycle, course/student pair or dashboard changes |
| `benchReplay` | Load the complete hot subscription history, following `hasMore` and checkpoints across pages |
| `benchAppend` | Construct and append a batch of one or 100 subscription events, with its own committed transaction |
| `benchGuardedSubscription` | Load the complete course history, derive enrollment state and append one subscription guarded by the final checkpoint |
| `benchAppendConditions` | Append one event guarded by 1, 10 or 100 precomputed conditions on other course streams |

Each iteration creates and removes its own tables. [CourseDataset](../../src/EventSourcing/Tests/Benchmark/CourseDataset.php)
provides deterministic, skewed course histories. Reads are checked against an in-memory reference; writes are
checked against expected persisted events and enrollment statuses. [BenchmarkTest](../../src/EventSourcing/Tests/BenchmarkTest.php)
protects these workloads in the `slow` group; run it with
`bin/phpunit --group=slow src/EventSourcing/Tests/BenchmarkTest.php`.
The benchmark's `variants()` provider owns dataset defaults and environment overrides.

With an `ultra-pgsql://` test DSN the default adapter is native. Use `ULTRA_BENCH_DBAL=doctrine`
to compare sequential execution with the same driver. Other drivers use the Doctrine adapter.
The configuration fingerprint includes the adapter. Run both measurements on the
[same network](../development.md#direct-postgresql-benchmarks).

```bash
for adapter in doctrine native; do
    ULTRA_BENCH_DBAL="$adapter" bin/phpbench run --filter=benchAppendConditions \
        --variant='^query-streams/bucket/.*/conditions-1$' --report=aggregate
done
```

A direct Docker comparison used PHP 8.5.13, PostgreSQL 18.6, the Ultra driver and the
bucket strategy with 1,000 seed events. Each cell gives the median of three run medians
in microseconds per operation, with 101 measured operations after ten warm-ups.
The benchmark checked the resulting event history after each run.

| Operation | QueryStreams Doctrine | QueryStreams native | HStore Doctrine | HStore native |
| --- | ---: | ---: | ---: | ---: |
| Append with one precomputed condition | 491 | 473 | 393 | 363 |
| Read, decide and append a subscription | 860 | 805 | 720 | 681 |
| Append without conditions | 205 | 206 | 176 | 175 |

The first two workloads can save one round trip. The last already uses one SQL statement.
The differences depend on network latency and the work done inside PostgreSQL.

For GIN maintenance comparisons, set `ULTRA_BENCH_INDEX_STATE` to `maintained` for `VACUUM (ANALYZE)` after
seeding, or `post-ingest` for `ANALYZE` alone. Preparation runs outside measurement and covers both the events
table and QueryStreams' identifier table. Autovacuum remains governed by server configuration: establish the
pending-list state before attributing a timing difference to GIN cleanup.

Read subjects warm the cache. Write subjects advance through streams round-robin and retain their writes
until the next iteration; a stream is revisited only after a full round. Use more revolutions than streams to
exercise growing guarded histories. Write warmup also adds events to that history. These sequential measurements
cover lock overhead; measuring contention requires concurrent producers.

### QueryStreams reads with shared identifiers

The following comparison uses `5ad21b28` as the baseline. PHP 8.5.13 and PostgreSQL 18.6
communicated over the [direct Docker network](../development.md#direct-postgresql-benchmarks)
with `pdo_pgsql`. Each journal held 120,000 events of a single type, in ten rounds of
12,000 products. One organization held 6,000 products and 100 others held 60 each.
The local-ID variant reused the same 60 product IDs in every small organization and
in the large one. The control journal omitted the organization identifier entirely.

Each call read ten products and returned 100 events. The table shows median milliseconds
from the PHP call through hydration, after `VACUUM ANALYZE`. The client alternated
revisions, warmed each scenario twice per run and verified the returned sequences and
page completion outside the timer. There were 42 samples per version with shared
identifiers and 228 per version for the control.

| Product IDs | Organization | `load(anyOf(...))` before → after | `loadMany()` before → after |
| --- | --- | ---: | ---: |
| Global | Large | 221.26 → 1.09 | 3.76 → 1.51 |
| Global | Small | 42.84 → 0.98 | 3.97 → 1.49 |
| Local | Large | 291.48 → 7.18 | 33.20 → 17.03 |
| Local | Small | 51.16 → 2.00 | 5.36 → 2.52 |
| Global | No organization | 0.87 → 0.85 | 1.32 → 1.28 |

The previous plan evaluated separate identifier checks for every scoped alternative.
The size of the gain depends on identifier selectivity and the query plan.
Treat small differences in the control as measurement noise.

### Append condition batches

For a before-and-after comparison, copy the same benchmark class to a worktree at `34c30d3` and run each
revision with the same dependencies and environment. The workload prepares checkpoints for 100 separate
course histories outside the timer. Each timed append writes to another stream.

```bash
ULTRA_BENCH_SEED_EVENTS=2000 bin/phpbench run --filter=benchAppendConditions --iterations=5 --revs=10 --report=aggregate
```

The SQL counts below cover the advisory lock, condition checks and insert. Transaction boundary calls
are outside these counts. Supplying 1, 10 or 100 nonempty conditions uses 3, 12 or 102 executions before
batching and three executions after batching.

PostgreSQL 18.6, PHP 8.5.11 and DBAL 4.6.0 with `pdo_pgsql`, using one client over loopback. The table
reports PHPBench's modal time per append in milliseconds, across five iterations of ten appends each.

| Implementation and lock strategy | 1 condition | 10 conditions | 100 conditions |
| --- | ---: | ---: | ---: |
| HStore, shared-exclusive | 2.276 → 2.074 | 6.291 → 3.917 | 44.770 → 19.521 |
| HStore, bucket | 2.357 → 1.932 | 6.087 → 3.971 | 43.248 → 20.447 |
| QueryStreams, shared-exclusive | 2.695 → 2.358 | 6.835 → 4.853 | 59.527 → 36.687 |
| QueryStreams, bucket | 3.112 → 2.653 | 9.212 → 4.699 | 68.786 → 38.906 |

At 100 conditions, throughput based on the modal times increased by 1.62× to 2.29× across these configurations.
