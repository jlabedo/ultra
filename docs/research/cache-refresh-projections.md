# Cache refresh and projections

For current behavior, use [Cache refresh](../cache-refresh/README.md) and
[Projections](../projections/README.md). [ADR 0006](../adr/0006-cache-families.md)
records the design choice.

| Investigation | Evidence |
| --- | --- |
| Which transaction sees the result? | [Append schedules](#one-append-two-possible-schedules), [flush waves](#process-one-wave-at-a-time) and [failure boundaries](#failure-and-reprocessing-boundaries) |
| What if data changes behind the cursor? | [Corrections during construction](#corrections-during-construction) and [pilot verification](#pilot-verification-scenarios) |
| Could row plans emit tags automatically? | [Proposed producer](#optional-producer-for-mappedtable) and [validation cases](#verification-before-enabling-automatic-production) |
| How does replay affect writers? | [Concurrent replay](#concurrent-replay-measurements), [append cost](#event-store-choice-and-append-cost) and [page size](#projection-traversal-page-size) |
| Why do grouped reads vary by environment? | [Published port](#why-grouped-reads-were-slower-through-the-published-port) and [direct network](#grouped-replay-on-the-direct-docker-network) |

## What is shared today?

A projection is already a cache of EventStore history. Its refresh calculation,
[ProjectionReplay](../../src/Projection/Runtime/ProjectionReplay.php), implements
[RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php). The choice of when to
run the calculation lives in [ProjectionRefresh](../../src/Projection/Runtime/ProjectionRefresh.php).

| CacheRefresh concept | Daily counts from current rows | Account balance from events |
| --- | --- | --- |
| Family | Daily counts | Projection name |
| Work key | All counters | `[]` |
| Tag | User and day | Account ID from `partitionBy` |
| Targeted refresh | Recount matching rows | Replay missing events for that account in order |
| Traversal | Walk user/day groups | Replay a journal page, skipping events already applied |
| Progress | Last group visited during the pass | Global cursor and local partition checkpoints |

The [daily counter](../../src/CacheRefresh/Tests/DailyCounts.php) needs no traversal
after a recount. A projection requests one to consolidate progress. CacheRefresh
stores opaque cursors. Each calculation interprets its own progress.

## One append, two possible schedules

Consider a credit to account A while the initial rebuild of A and B is incomplete.
The diagram follows one matching projection. The same append can feed both modes
in different families. Buffered appends reach this point at application flush.

```text
                      ProjectingEventStore.append
                                   |
                 Open or join the source transaction
                 Resolve the work and lock A
                 Persist the credit in the EventStore
                 Finish any remaining source writes
                                   |
               +-------------------+-------------------+
               |                                       |
          SYNCHRONOUS                          ASYNCHRONOUS (default)
               |                                       |
       refreshScopes(A)                        Record request (work, A)
       Write balance + local progress          If new work, request traversal
       Request traversal                               |
               |                                       |
    =========== COMMIT SOURCE =============    ======== COMMIT SOURCE ========
       A includes the credit                   A may still be stale
                                                       |
                                               Worker takes the tag batch
                                               Executor locks A
                                               refreshScopes(A)
                                               Write balance + local progress
                                               Ensure traversal is pending
                                                       |
                                               ======== COMMIT BATCH =========
                                               A's tag request is satisfied
```

Both calls to `refreshScopes(A)` combine global and partition progress, then read all
missing pages for A. The first synchronous write may pay for A's entire history.
A synchronous failure aborts the source write. An asynchronous handler failure
leaves the committed credit intact and defers the failed request for retry.

A [receipt](../cache-refresh/README.md#waiting-for-your-own-writes) can track the
asynchronous tag request. The synchronous branch adds no wait. Helping a worker
during `await()` still happens after the source commit.

## Why both modes use a worker

A traversal can run before or between tag batches. Here is one possible ordering
when the targeted refresh finishes first.

```text
Journal for projection       A +10       B +7       A +5 (new credit)
                               |           |          |
Targeted refresh of A        apply         .        apply     A = 15
Global traversal             skip        apply      skip      A = 15, B = 7
```

The traversal locks the tags in its page and checks the persisted event sequences
against local checkpoints. It commits the missing effects and global progress
together. Once global progress covers A's local checkpoint, the worker can remove
it. A fresh balance for A says nothing about B until B has also been processed.

See [partition replay and rollback tests](../../src/Projection/Tests/PartitionProjectionTest.php)
and [worker and receipt tests](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php).

## Pilot design without projection segments

Projections share [typed families’ calculation contracts](../cache-refresh/README.md#incremental-refresh-by-tag).

A producer invalidates a **tag** describing changed source data. Each interested
family maps the tag to the **scopes** it must bring up to date. Several tags can
resolve to the same scope. Deduplicate those scopes within each refresh wave.

```text
    OrderPlaced for A       OrderCancelled for A
            |                         |
            +------------+------------+
                         |
              orders projection, scope A
                         |
             +-----------+-----------+
             |                       |
        synchronous             asynchronous
      source transaction       request -> worker
             |                       |
             +-----------+-----------+
                         |
             Finish scope A in one transaction
             Flush materialized writes and save local progress
                         |
             Optional downstream tag CustomerOrders(A)
                         |
             Route to interested families
```

The mode belongs to the consuming family. A synchronous downstream calculation
runs in the transaction that materializes its source, which can be a worker
transaction. An asynchronous request commits alongside the source change.
Keep materialization buffers separate from pending application writes.

### One traversal per projection

Keep `partitionBy` for ordering, targeted replay and write isolation. Drop hash
routing, range ownership, split, merge and multi-range cursor rotation. A projection
has one internal work with a single EventStore checkpoint including gaps.
The [traversal worker](../projections/README.md#partition-ordering) reads by event type and skips
events missing the partition identifier before locking partitions.

```text
    Projection orders
      traversal cursor       one checkpoint for the journal query
      local cursors          A, D, ... only where needed
      targeted requests      distinct scopes awaiting refresh
```

Only traversal batches can yield and resume in another transaction. Targeted
refresh may read several pages but finishes in one transaction. A local cursor
records applied history. A traversal skips covered events and retires local
progress when the global checkpoint covers it.

With the [current worker lock](../../src/CacheRefresh/Postgres/RefreshWorker.php),
one worker at a time advances a projection, including its targeted batches.
Different projections can run concurrently. Synchronous appends still lock affected
partitions before event sequence assignment. Traversals must coordinate with those
writes even with a single worker. A current-state calculation must avoid publishing
a stale read, for example by locking the scope before reading its source.

### Where a work still carries domain information

The [Compliance example](../../examples/compliance/README.md) rebuilds each
account and qualification independently. Each pair has its own cursor and becomes
visible when its last page commits. A subject change can require a targeted
correction even during that rebuild. Keep these independent traversals available
to families that need them. A producer need not know their storage IDs.
A local cursor for a subject must distinguish the account and qualification
whenever the same subject can have different progress in each.

### Routing a tag to a scope or a traversal

In the pilot, a family route may return zero or more targets. Each target names
an instance (implicit for a projection) and requests one of two operations.

| Proposed source tag | Consuming family and instance | Request |
| --- | --- | --- |
| Order placed for customer A | Customer orders, single instance | Refresh scope A |
| Evidence changed for subject S in account A | Eligibility, each qualification Q of A | Refresh scope S in (A, Q) |
| Requirements defined for Q in account A | Eligibility, (A, Q) | Ensure the instance exists and request a traversal |

The producer supplies only the source identity. The route owns the lookup of
affected instances. Compile subscriptions by tag type and resolve data-dependent
targets in batches at runtime. The [eligibility route](../../examples/compliance/src/Refresh/EligibilityRefresh.php)
groups accounts for a single lookup. If one batch creates a qualification
and changes evidence, resolve the evidence tags after the source rows have flushed
so the lookup includes the new qualification. EventStore partitions are known
before append and still need their locks before sequence assignment.

The family mode governs targeted refresh. A traversal always runs on the worker,
including for a synchronous family. A caller needing an entire recalculation at
commit must model it as a bounded targeted refresh. A traversal request promises
scheduling at commit, with completion tracked separately.

### Corrections during construction

Consider a qualification whose scan visits subjects in alphabetical order.

```text
Transaction       Action                                Durable outcome
Worker page 1     Evaluate A through M                  A eligible, cursor M
Source change     Remove A's last evidence              Correction for A
Worker page 2     Evaluate N through Z                  End of pass
Targeted batch    Re-evaluate A against current rows    Remove A from eligibility
```

This is one possible asynchronous ordering. A synchronous correction would run
in the source transaction. Never discard a scope request simply because a
traversal is pending. Finishing a pass does not imply all corrections have
committed. A reader requiring that stronger guarantee needs an explicit
visibility rule. Keep the receipt for a correction separate from traversal progress.

If requirements could also **change** during the scan, subjects A through M
might all be stale. Queue another pass after the current one. The existing
[worker guarantee](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php)
starts the next pass at the cursor retained by the family. For
[eligibility](../../examples/compliance/src/Refresh/EligibilityRefresh.php)
the final page returns null, so the next pass starts at the beginning.
For projections the retained checkpoint resumes journal replay. Resetting that
checkpoint against a populated model could apply events twice.

## Flush orchestration

Keep the [ordered application flush](../adr/0003-defer-transactions-to-ordered-flush.md)
and one [unit of work](../../src/UnitOfWork/Runtime/UnitOfWork.php).
Reserve the lowest priority for draining pending invalidations so even late
source writes are visible to dynamic routes.

```text
Application runner                         Direct append          Worker batch
  open or join transaction                 open or join           transaction / savepoint
  1. flush source group once                 lock partitions        reserve input
     EventStore locks before append          persist events          run reserved calculation
     finish all other source writes          collect targets         flush output
  2. drain application invalidations         drain local targets     drain emitted tags
                |                                    |                     |
                +------------------------------------+---------------------+
                                                     |
                                 same refresh executor, caller's transaction
```

The [append integration](../../src/Projection/Runtime/ProjectionRefresh.php)
retains pre-append locks and hands resolved targets to the enclosing flush
on the buffered path. See [the queue contract](../cache-refresh/README.md#refresh-after-source-writes).
A direct append has no later flush and drains its own targets before returning.
Make this ownership explicit when wiring the two paths. An active transaction
alone cannot tell them apart. A worker or direct append must never drain or clear
tags buffered by an unrelated application operation.

The invalidation participant reports pending work even for a tag-only operation.
Its flush must also see tags emitted during source flush. On failure or abandoned
work, clear its pending tags with the application buffers. After success another
flush without new inputs has no effects. No changes to the general
[UnitOfWork contract](../transactions/README.md) are needed for this ordering.

### Process one wave at a time

1. Detach the current inputs. Resolve dynamic routes against the flushed source
   and combine them with pre-routed append targets. Group by family and key.
2. Persist asynchronous requests and traversals. A reserved worker input is
   already due for execution. Never route it back through its own mode switch.
3. For each synchronous batch, acquire the relevant scope locks in stable
   order before reading current values and cursors. Keep any earlier append
   locks. Execute the calculation in the caller's transaction.
4. Persist pending calculation writes and cursor changes in the same transaction.
   Capture new tags in the next wave. Complete all batches in this wave before resolving those tags.
5. Repeat while new inputs exist. Leave commit to the caller. A worker consumes
   its reserved input atomically with the whole chain.

The PostgreSQL worker uses
[runInTransaction()](../../src/UnitOfWork/Runtime/UnitOfWork.php)
inside its savepoint. Application flushes reuse the same participants
for synchronous calculations and clear buffers at the end of the scope.
A family that reads another view must depend on tags emitted after changes
to that view. Ordering siblings by name cannot establish
a data dependency.

### Failure and reprocessing boundaries

| Entry | If a downstream synchronous calculation fails |
| --- | --- |
| Application or direct append | Abort the source transaction or mark a joined transaction rollback-only. Discard all pending waves. |
| PostgreSQL worker | Roll back the entire chain within the [batch savepoint](../../src/CacheRefresh/Postgres/RefreshWorker.php). Defer the original request for retry when the transaction remains usable. |
| Asynchronous child after source commit | Retry the child independently. The upstream commit stands. |

A diamond dependency can produce the same scope in two different waves. For
example, A updates D directly and also updates B, which updates C and then D.
D must run again after C flushes. Deduplicating for the entire transaction could
leave D stale. The compiler rejects cycles in declared tag dependencies, including
edges across worker transactions. Direct low-level requests bypass this check.
The 64-wave limit only bounds work inside one transaction. Stable ordering
within a wave cannot prevent every deadlock across waves. The [PostgreSQL
suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php) exercises a
late lock conflict and retry.

### Pilot verification scenarios

- A source participant ordered after buffered append changes a row needed by a
  synchronous calculation. The calculation reads the final row. A tag-only
  operation triggers a flush. A second empty flush produces no work.
- Fail the second calculation after the first has flushed. Verify that source,
  both views, cursor changes and queued requests roll back. Retry with clean
  buffers and check that each event applies once.
- Run a worker and a direct append with unrelated application rows and tags
  pending. Neither entry point may consume those buffers.
- Under PostgreSQL, exercise a worker failure inside the savepoint and a late
  lock conflict. Verify the fate of the original request and receipt separately.

## Typed invalidations in practice

The [cache contract](../cache-refresh/README.md#typed-invalidations) shows a selector for
customer revenue. The [integration suite](../../src/Projection/Tests/CacheFamilyIntegrationTest.php)
exercises an asynchronous projection feeding a synchronous summary and then a search
cache. Two events in one batch can yield the same scope. The projection applies both,
the summary recalculates once, and the worker commits a search request alongside both
materializations. A later page may invalidate that scope again.

[Compliance](../../examples/compliance/README.md) exercises batched lookups. Suppose
account A has Q1, account B has Q3 and one batch defines Q2 for A and withdraws
evidence for subject S in A. The route runs after writing the source rows and
discovers Q1 and Q2 in one query. CacheRefresh registers both instances before
dispatch. The route order does not affect the required work.

| Key | Operation |
| --- | --- |
| (A, Q1) | Refresh S |
| (A, Q2) | Refresh S |
| (A, Q2) | Traverse |

Q3 receives no request. The traversal and correction for Q2 remain independent.

## Optional producer for MappedTable

**Proposal.** Applications currently supply explicit tags or use EventStore routing.
A future integration could derive the same tags from [coordinated row writes](../stored-state/mapped-table.md#coordinated-flush).
The cache engine only consumes the resulting tags. MappedTable keeps ownership
of plan semantics. Keep the integration optional in both packages.

### A declaration for Compliance

The [schema method](../../examples/compliance/src/ComplianceSchema.php) declares
several tables, so each proposed attribute explicitly selects its row set.
Map tag constructor arguments to physical key columns by name. A watched
column restricts ordinary updates. Inserts and removals affect membership.

```php
#[Invalidates(
    rowSet: ComplianceSchema::EVIDENCE,
    tag: SubjectEvidence::class,
    by: ['account' => 'account_id', 'subject' => 'subject_id'],
)]
#[Invalidates(
    rowSet: ComplianceSchema::QUALIFICATIONS,
    tag: QualificationRequirements::class,
    by: ['account' => 'account_id', 'qualification' => 'qualification_id'],
    columns: ['requirements'],
)]
final class ComplianceInvalidations {}
```

A proposed compiler pass would resolve the row sets and validate key columns,
tag arguments and watched columns. Adding or removing evidence for the same
subject produces one source identity per wave. Defining a qualification requests
its traversal. Changing only `ready` must never schedule that traversal again.
Today [EligibilityRefresh](../../examples/compliance/src/Refresh/EligibilityRefresh.php)
sets that flag with direct SQL, outside any mapped plan. Keep this exclusion if
the flag moves into a mapped update. Pick one producer for each change when
adopting the integration.

### Derive from the final plan

The [coordinator](../../src/StoredState/MappedTable/MappedTableUnitOfWork.php)
already snapshots the final plans before handing them to the adapter. An
optional observer can collect candidate identities from these snapshots
before the write, without another SELECT. Release them to the current wave's
collector only after the adapter succeeds, in the same transaction. On failure
discard the candidates. Resolve dependent lookups after the source group or
materialization batch has finished flushing.

| Final plan | Proposed behavior |
| --- | --- |
| Expectation only or cancelled insertion without a write | Emit nothing |
| Insert, delete, replace or upsert with a complete key | Invalidate the key-derived identity |
| Ordinary update | Include assignments, increments and expressions affecting watched columns |
| Conditional update or delete that may match zero rows | Allow a redundant refresh of the known scope |
| Owner reconciliation including an empty retained set | Invalidate the owner if its key supplies the entire tag |
| Whole-table cleanup or missing owner components | Require an explicit broader invalidation strategy before opting in |

A tag means the result *may* be stale. The adapter returns no list of changed
rows. A plan-based observer cannot prove that a conditional write changed data.
A reconciliation can delete rows absent from the explicit row plans. Reject
unsupported cleanup before writing in an opted-in mapping, or use explicit
tags for that mapping. Never silently omit those deletions.

### Mutable identifiers need both values

For orders keyed only by order ID, moving an order from A to B requires both
`CustomerOrders(A)` and `CustomerOrders(B)`. Reading the row after the flush
only reveals B. Deletion can leave no row to read. Keep these invalidations
explicit in the first version and use a checked previous value for the move.
If both customer and order belong to the immutable key, deleting the old key
and inserting the new one already supplies both identities.

[QueryGuardRule](../../src/StoredState/MappedTable/Guard/QueryGuardRule.php)
illustrates how checked values can support a later extension. Its
[guard protocol](../stored-state/query-guards.md) protects decisions and has
different locking semantics. Reuse the plan analysis where applicable without
acquiring guard locks merely to produce tags.

### Verification before enabling automatic production

Compare explicit and derived targets for the same Compliance batch on both
adapters. Cover a failed write, a cancelled insert, a conditional no-op, empty
owner reconciliation, a change to `ready` alone and a new qualification sharing
a flush with evidence withdrawal. Trace SQL to check that extracting source
identities adds no reads. Dynamic routing can still require a grouped lookup.

## Verification

The [replay guarantees](../projections/README.md#guarantee-suites) cover ordering,
late commits and targeted corrections during backfill. The [worker suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php)
covers a lock conflict in a later wave and retry of the original request.

## First implementation measurements

These results describe the revisions and environments named in each experiment.
To repeat them, use the [direct PostgreSQL protocol](../development.md#direct-postgresql-benchmarks)
and validate the resulting views before comparing timings.

Local PostgreSQL 18.6, QueryStreams, comparing `ba1c7d55` with the single-work
implementation. The [queue comparison](../../src/Projection/Tests/Benchmark/queue-comparison.php)
ran `backlog --trace` three times per checkout, alternating old and new. Each run
checked the resulting views for 512 events in 32 appends and used one worker.

| Metric | Original | Single work |
| --- | ---: | ---: |
| Producer database calls | 256 | 224 |
| Worker database calls | 801 | 801 |
| Refresh batches | 38 | 38 |
| Median total append time | 115.3 ms | 104.5 ms |
| Median drain time | 826.2 ms | 733.7 ms |

The fixed-work lookup saves one routing lock call per append on registered
families. The timings are local observations. This scenario drains after all
appends, so it cannot establish concurrent throughput or the effect of retiring
parallel replay of a previously split projection.

## Concurrent replay measurements

The [concurrent replay benchmark](../../src/Projection/Tests/Benchmark/concurrent-replay.php)
compares the original unsplit projection at `ba1c7d55` with fixed instances at
`a254a6f3`. Install dependencies in each checkout. Run the same script from the
new checkout, alternating the two commands seven times.

```sh
php src/Projection/Tests/Benchmark/concurrent-replay.php /path/to/ba1c7d55
php src/Projection/Tests/Benchmark/concurrent-replay.php .
```

On local PostgreSQL 18.6 with QueryStreams, seed 4,096 events across 32 partitions.
One worker signals after committing the first 32-event page. Start timing and
append 64 synchronous events individually, twice through the same partitions.
The worker process was still running at the last append in every sample. Include
worker exit and the final drain in elapsed time. Check that the queue is empty
and all 32 counters reached 130.

| Median across seven runs | Original | Fixed instances |
| --- | ---: | ---: |
| Within-run append p95 | 31.23 ms | 31.08 ms |
| Elapsed time | 1.121 s | 1.230 s |
| Remaining events per second (4,128 / elapsed time) | 3,683 | 3,356 |
| Throughput range across all runs | 3,477–3,876 | 3,191–3,910 |

Median throughput fell by about 9% while append p95 stayed close to 31 ms.
The ranges overlap. These local runs measure the combined changes under one
workload. They cannot isolate the cost of a particular change or predict the
benefit of parallel replay at larger volumes.

## PostgreSQL round trips

Compared with `3cac6959`, a registered projection combines the identity lookup
and partition locks. Synchronous calculation reads global and local cursors
together after taking those locks. A worker consumes targeted requests and
conditionally schedules the next traversal in one statement after processing
dependent invalidations.

The following local PostgreSQL 18.6 measurements use QueryStreams and five
alternating runs of each checkout. Use the same scripts from the new checkout
with the checkout path as the first argument. Run `queue-comparison.php` with
`backlog --trace` and `sparse --trace`, and `concurrent-replay.php` with
`--trace`. Counts include transaction commands. Durations are medians.

| Scenario and phase | Calls before | Calls after | Time before | Time after |
| --- | ---: | ---: | ---: | ---: |
| Backlog, 32 appends | 224 | 192 | 106.1 ms | 101.4 ms |
| Backlog, worker | 801 | 791 | 753.8 ms | 745.8 ms |
| Sparse, 64 appends | 400 | 352 | 122.3 ms | 113.4 ms |
| Sparse, worker | 2,832 | 2,720 | 953.1 ms | 906.6 ms |
| Concurrent, 64 appends (time per append at p95) | 768 | 640 | 31.10 ms | 29.45 ms |

Concurrent throughput varied from run to run, with medians of 3,436 and
3,356 events per second respectively. These samples show fewer driver calls
and no clear gain in total concurrent throughput.

The [single-partition benchmark](../../src/Projection/Tests/Benchmark/partition-append.php)
ran three times per checkout with `query-streams 100 31`. The median of the
three append p50 measurements fell from 3.49 to 3.17 ms after consolidation.
With 1,000 events still to replay it went from 27.66 to 27.77 ms.

A separate experiment grouped targeted reads for nearby partition checkpoints.
It cut backlog worker calls from 801 to 408 but increased median drain time
from 733 to 836 ms in five alternating trials. We initially retained independent reads.
The follow-up below isolates the reversal in timing. See [current measurements](#grouped-replay-on-the-direct-docker-network) for the refined algorithm.

### Why grouped reads were slower through the published port

We reran the [backlog workload](../../src/Projection/Tests/Benchmark/queue-comparison.php)
with tracing on an isolated PostgreSQL 18.6 server. The baseline was `3cac6959`,
before the round-trip changes above. The experimental variant combined up to
32 partitions in a 128-position journal window, read from the earliest floor
and filtered already covered sequences in PHP. Both variants processed 38
batches and passed the read model checks.

| Client and route to the same server | Alternating runs per variant | Independent reads, median drain | Grouped reads, median drain |
| --- | ---: | ---: | ---: |
| macOS, Docker Desktop published port | 7 | 723 ms | 861 ms |
| Linux PHP container, published port via host.docker.internal | 5 | 802 ms | 820 ms |
| Same Linux image, direct Docker bridge | 5 | 145 ms | 88 ms |
| Same Linux image, database network namespace | 7 | 141 ms | 89 ms |

Grouping reduced event reads from 395 to 42 and increased returned rows from
1,817 to 2,172. On the macOS runs, median PostgreSQL planning plus execution
time fell from 71 to 61 ms according to `pg_stat_statements` with planning
tracking enabled. PHP process CPU time fell from 67 to 61 ms. A separate
measurement of response sizes found 28 event responses of at least 8 KiB
with independent reads and 39 with grouping. The **next** command often
stalled, which made the advisory lock query look expensive in driver traces.
PostgreSQL spent about 2 ms executing all those lock queries per run.

To isolate the effect, use one PDO connection and fetch the entire result
of `SELECT repeat('x', 8192)`. Then time `SELECT 1` through result fetching.
Repeat 15 times and compare with a payload of 8,000 bytes. On Linux PHP 8.5.13
through the published port the median for the second query rose from about
0.25 ms to 17 ms. In the database network namespace both took about 0.02 ms.
This reproduces the delay without Ultra. The precise transport mechanism
remains unverified.

Use the direct bridge for comparisons of replay algorithms and report
published-port measurements separately. Check returned row counts alongside
round trips to quantify the cost of reading from a shared checkpoint.

## Grouped replay on the direct Docker network

Revision `1dfc8f87` grouped up to 32 partitions in a 32-position window
and excluded observed positions in the EventStore query. Grouping preserved
work identity, scheduling and the number of workers.

We ran the three [reference scenarios](../development.md#direct-postgresql-benchmarks)
on a direct Docker bridge with PHP 8.5.13 and PostgreSQL 18.6, QueryStreams and
tracing enabled. The table shows medians of seven samples after one warmup,
reversing checkout order on each round. We measured the two historical
revisions in the first series and repeated the final pair together after
optimizing stable single-partition pages. Each run checked the read models.

| Metric | Original `ba1c7d55` | Fixed instances `3cac6959` | Before grouping `2ef752ec` | Grouped |
| --- | ---: | ---: | ---: | ---: |
| Backlog worker calls | 801 | 801 | 791 | 408 |
| Backlog event queries | 395 | 395 | 395 | 52 |
| Backlog event rows returned | 1,817 | 1,817 | 1,817 | 1,817 |
| Backlog drain (ms) | 140.7 | 140.4 | 141.3 | 88.6 |
| Sparse drain (ms) | 349.3 | 351.2 | 345.0 | 353.7 |
| Concurrent append p95 (ms) | 3.37 | 3.23 | 3.27 | 3.29 |
| Concurrent remaining events/s | 10,829 | 10,871 | 10,723 | 10,869 |

Backlog event counts come from `pg_stat_statements` on an isolated database
during worker drain, including lookahead rows. The grouped worker completed
the same 38 batches in 37% less time than the preceding version. No extra
event rows were returned on this dataset. Other distributions can still
require bounded rereads. Sparse and concurrent scenarios append one event
at a time. Sparse drain took 2.5% longer at the median with overlapping
ranges (298–358 ms before and 342–365 ms after). Concurrent throughput ranges overlapped (10,467–10,990 before
grouping and 10,568–10,968 after). These runs establish a gain for batched
replay only.

For the [single-partition scenario](../../src/Projection/Tests/Benchmark/partition-append.php)
we ran `query-streams 100 31` five times per version. The median of the five
append p50 values moved from 4.27 to 4.24 ms with 1,000 historical events
to apply and from 1.19 to 1.18 ms after consolidation.

## Independent cursors

We compared `1dfc8f87` with [independent partition reads](../projections/README.md#partition-and-traversal-checkpoints)
on the same direct Docker setup. We alternated checkout order and took the
median of seven runs after one warmup per checkout.

| QueryStreams | Grouped | Independent |
| --- | ---: | ---: |
| Backlog worker calls | 408 | 394 |
| Backlog event queries | 52 | 38 |
| Backlog event rows returned | 1,817 | 1,817 |
| Backlog drain (ms) | 89.2 | 86.3 |
| Sparse drain (ms) | 345.0 | 350.4 |
| Concurrent append p95 (ms) | 3.25 | 3.33 |
| Concurrent remaining events/s | 10,434 | 10,623 |

Each of the 38 backlog batches now needs one journal query. The sparse
and concurrent runs showed overlapping ranges for drain time and throughput.
The sparse worker made 2,720 calls in both versions.

To isolate distant cursors, append 64 events for each of 64 partitions in
contiguous blocks. Set each local checkpoint to the end of its block and
leave the global cursor empty. Append one more event per partition and
analyze the tables. Time one `ProjectionReplay::refreshScopes()` call with
all 64 scopes, check 64 cursor updates and 64 counters at one, then roll
back. After one warmup, the median of seven runs moved from 29.2 to 3.7 ms
on QueryStreams and from 22.7 to 21.9 ms on HStore. Both went from 64
journal queries to one, with 64 counter writes unchanged.

On QueryStreams, a merge join could scan intervening journal rows for each
input. Driving primary key lookups from the ordered identifier index avoided
that scan. HStore can still scan intervening rows to evaluate containment,
so the reduction in round trips alone gives little timing benefit here.

## Event store choice and append cost

For the [PostgreSQL variants](../event-sourcing/postgres.md#choosing-an-implementation),
we prioritized reads with independent cursors. On revision `51930107`, a
100,000-event journal with 10,000 courses and ten interleaved events per
course took 0.47 ms with HStore and 0.30 ms with QueryStreams to replay
one course and derive enrollment state (200 reads per store). Reading 16
courses in one `loadMany()` from sequence 98,000 took 5.42 and 0.44 ms
respectively. With the 16 starting positions cycling from 0 to 90,000
in steps of 10,000, medians reached 165 and 1.17 ms over 19 calls. These
are warm, maintained-index reads without projection handlers.

Storage and bulk work favored HStore. On the separate 100,000-event
[CourseDataset](../../src/EventSourcing/Tests/Benchmark/CourseDataset.php)
with 240 courses, total tables and indexes occupied 44.3 MiB for HStore
and 83.5 MiB for QueryStreams. A full rebuild of the partition counter
with 11,000 events took 226 and 289 ms respectively.

We also tried dropping the secondary sequence index on `event_domain_ids`
and checking dimension presence directly in the event JSONB. Finding a
dimension present only in the final event after the 100,000-event seed went
from 0.36 to 8.65 ms. We retained the index. The standalone `xid` index
was unused by journal predicates and could be omitted independently.

### Single-statement append

We compared `51930107` with inline acquisition for unguarded appends and
the smaller index set. We used PHP 8.5.13 and PostgreSQL 18.6 on a direct
Docker bridge, PDO, shared-exclusive locks and the
[EventStore benchmark](../event-sourcing/postgres.md#benchmarks) with
1,000 seed events per run. Six runs per version alternated order in pairs.
Each run discarded five warmups, then measured 80 individual operations
or 15 batches of 100. The following times are medians in milliseconds.

| Operation | HStore before | HStore after | QueryStreams before | QueryStreams after |
| --- | ---: | ---: | ---: | ---: |
| Append one event | 0.372 | 0.251 | 0.417 | 0.288 |
| Append 100 events | 3.756 | 3.654 | 4.029 | 3.976 |
| Replay, decide and conditionally append | 0.709 | 0.728 | 0.811 | 0.818 |

The largest gain was on standalone single writes. Guarded operations still
need a fresh snapshot after locking. Their small timing differences give
no evidence of a speedup.

On the [backlog workload](../development.md#direct-postgresql-benchmarks)
with QueryStreams, tracing and 32 appends of 16 events each, producer
calls fell from 192 to 160. The worker still made 394 calls. After one
warmup per version, the median of 15 alternating samples was 55.4 vs
56.5 ms for the producer and 84.3 vs 82.5 ms for the worker. End-to-end
medians were 139.4 and 139.1 ms with overlapping ranges. This workload
shows fewer round trips and essentially unchanged total time.

## Single pending requests

Compared with `c4712b24`, the PostgreSQL worker can lock a work and
retrieve its only pending request in one statement. The request lock
rechecks deletion and the retry deadline. Multiple pending requests and
receipt-driven waits still use a fresh snapshot after locking the work.
Saving one tag cursor uses a direct upsert or delete. A completed traversal
skips preparing a continuation and aggregating receipts.

We ran the [direct PostgreSQL benchmarks](../development.md#direct-postgresql-benchmarks)
with PostgreSQL 18.6, PHP 8.5, QueryStreams and driver tracing. Two series
of 8 and 16 pairs alternated checkout order, each after one warmup per
checkout. Counts include transaction commands. Times are medians across
all 24 measured runs per checkout.

| Worker workload | Batches | Calls before | Calls after | Time before | Time after | Faster runs |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Sparse, drain after each of 64 appends | 224 | 2,720 | 2,496 | 408.1 ms | 300.5 ms | 23/24 |
| Backlog, drain after 32 appends of 16 events | 38 | 394 | 366 | 96.1 ms | 82.0 ms | 21/24 |

Producer calls stayed at 256 and 160 respectively. In concurrent replay,
the median append p95 went from 3.84 to 3.67 ms, with 576 producer calls
in both versions. Median replay throughput fell from 9,793 to 9,490 events
per second and was lower in 16 of 24 pairs. The ranges overlapped widely
(3,048–11,096 and 3,792–10,741 events per second). The queue savings are
repeatable, while concurrent replay may incur a small throughput cost.

A second comparison of `c4712b24` and `82253b51` ran after other PostgreSQL
work on the host had reportedly ended. With the same setup, one warmup
and 24 alternating pairs, median sparse drain time fell from 341.9 to
264.9 ms (24 wins) and backlog drain time from 83.8 to 75.5 ms (22 wins).
Driver call counts were unchanged from the table above.

The worker was still active at the last append in every concurrent run.
Median append p95 went from 3.20 to 3.24 ms. Median replay throughput
fell from 10,913 to 10,506 events per second (3.7% lower), with lower
throughput in 20 of 24 pairs. The slowdown persisted under lighter load.

### Continuations during concurrent replay

A worker trace showed why a second pending request mattered. With
`82253b51`, selection checked for a single request on every page, yet
129 of 131 batches still issued a separate batch read. A pending
whole-work signal prevented the shortcut even though it must wait
until the traversal finishes.

The partial unique index `cache_refresh_continuation` allows only one
continuation per work. Once the oldest eligible request is a continuation,
it determines the entire batch. The worker locks and rechecks that row
directly. Receipt-driven waits retain their fresh snapshot. In a separate
instrumented run this left one extra batch read across 131 batches.

On the same direct PostgreSQL setup, we rotated through all six checkout
orders four times after warmup. The worker remained active through the
last append in every run. Each version made 576 producer calls.

| Median across 24 concurrent runs | Replay events/s | Append p95 |
| --- | ---: | ---: |
| Original worker (`c4712b24`) | 10,751 | 3.21 ms |
| Single pending request (`82253b51`) | 10,551 | 3.24 ms |
| Single pending request or continuation | 12,105 | 3.18 ms |

The continuation optimization beat each earlier version in 23 of 24
replay comparisons. Against `82253b51`, median worker time changed
from 265.7 to 263.9 ms for sparse refreshes and from 75.8 to 75.4 ms
for backlog. Call counts stayed at 2,496 and 366 respectively.

## Projection traversal page size

We varied the traversal page size on `347bfb9e` with PostgreSQL 18.6,
QueryStreams and the direct Docker network. A temporary variant of the
[concurrent replay benchmark](../../src/Projection/Tests/Benchmark/concurrent-replay.php)
started timing immediately before launching the worker so the first
page counted in every run. We seeded 128 or 512 rounds of 32 events,
then appended 64 synchronous events after the first page committed.
Every run checked all 32 counters and an empty queue. The worker was
still active at the last append in every measured run.

The table reports median elapsed time through final drain and median
within-run append p95 over eight runs per configuration after warmup,
rotating page sizes. The shorter history starts with 4,096 events and
the longer one with 16,384.

| Events per page | Short total | Short append p95 | Long total | Long append p95 |
| ---: | ---: | ---: | ---: | ---: |
| 100 | 172.0 ms | 3.21 ms | 934.5 ms | 4.64 ms |
| 256 | 141.7 ms | 3.15 ms | 436.3 ms | 4.61 ms |
| 512 | 134.6 ms | 3.16 ms | 277.0 ms | 4.60 ms |
| 1,024 | 125.7 ms | 3.11 ms | 207.2 ms | 4.63 ms |

Pages of 1,024 finished sooner than pages of 512 in all 16 comparisons.
The [default traversal size](../projections/README.md) reflects this
workload with small events and a buffered counter. Larger pages increase
the amount of work held in one transaction. Heavy handlers and large
payloads may warrant a smaller page.
