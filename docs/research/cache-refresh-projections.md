# Cache refresh and projections

Examples and experiments for the [proposed cache family architecture](../adr/0006-cache-families.md). The current contracts live in
[Cache refresh](../cache-refresh/README.md) and [Projections](../projections/README.md).

## What is shared today?

A projection is already a cache of EventStore history. Its refresh calculation,
[ProjectionReplay](../../src/Projection/Runtime/ProjectionReplay.php), implements
[RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php). The choice of when to
run the calculation lives in [ProjectionRefresh](../../src/Projection/Runtime/ProjectionRefresh.php).

| CacheRefresh concept | Daily counts from current rows | Account balance from events |
| --- | --- | --- |
| Family | Daily counts | Projection name |
| Work key | All counters | `all` for new projections |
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

One work per projection is implemented. Generic typed routing and the shared executor below remain proposals.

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
The traversal must still exclude events missing the partition identifier, using a
[dimension query](../event-sourcing/event-store.md#domain-identifier-values).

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
targets in batches at runtime. The [current source projection](../../examples/compliance/src/SourceProjection.php)
already groups accounts for a single lookup. If one batch creates a qualification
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
and one application runner. Assemble a root [composite](../../src/UnitOfWork/Runtime/CompositeUnitOfWork.php)
with two children in fixed order. The first is the existing ordered group of
source participants. The second drains pending invalidations. Keep configurable
priorities inside the source group so even the last source is visible to a cache
query. A low priority on a refresh listener alone cannot guarantee this order.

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
4. Flush and clear isolated materialization buffers for that batch. Save the
   returned cursor changes only after the writes succeed. Capture new tags in
   the next wave. Complete all batches in this wave before resolving those tags.
5. Repeat while new inputs exist. Leave commit to the caller. A worker consumes
   its reserved input atomically with the whole chain.

Use sequential calls to
[runInTransaction()](../../src/UnitOfWork/Runtime/TransactionalUnitOfWorkRunner.php)
on a dedicated materialization runner. Return from one call before starting
the next. The pending tags for the next wave live outside its cleared row
buffers. There is no recursive flush of application participants and no need
for a runner per family. A family that reads another view must depend on tags
emitted after changes to that view. Ordering siblings by name cannot establish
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
leave D stale. For the pilot, require acyclic dependencies. A bounded wave count
can abort runaway synchronous execution but cannot detect a cycle crossing
worker transactions. Stable ordering within a wave also cannot prevent every
deadlock across waves. These remain constraints to test before enabling
arbitrary composition.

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

## Proposed PHP API by example

These sketches retain the existing projection attributes. The cache attributes
and repository methods illustrate proposed integrations and application code.
Route a source tag to a stable target before
deferring execution. A worker consumes resolved targets without running the
original routing query again.

### What crosses the process boundary?

Keep the tag object in the producing process. Capture identifier values when
`invalidate()` is called, even if a dynamic lookup must wait for the flush.
Route before commit and persist only the resolved target. A worker needs the
family, instance key and scope to reload the source. It never needs the PHP
class of the original tag. The same executor receives the same canonical
identifiers in both modes.

| Source in the producer | Family | Key | Scope |
| --- | --- | --- | --- |
| CustomerOrders("01") | customer_revenue | `[]` | `["01"]` |
| OrderPlaced for "01" | orders | `[]` | `["01"]` |
| OrderCancelled for "01" | orders | `[]` | `["01"]` |
| SubjectEvidence("A", "S") | compliance_eligibility | `["A","Q1"]` | `["S"]` |
| Same evidence, second qualification | compliance_eligibility | `["A","Q2"]` | `["S"]` |
| QualificationRequirements("A", "Q2") | compliance_eligibility | `["A","Q2"]` | `null` |

The pilot assigns one fixed key shape and one fixed scope shape per family.
Use ordered lists of canonical strings internally. An empty key denotes the
single instance. A null scope requests traversal. A one-part scope is exposed
as a string to PHP handlers. Distinct kinds of scope within a family would
need a stable discriminator if their identifiers can overlap.

Follow the [EventStore identifier convention](../event-sourcing/event-store.md#domain-identifier-values)
for each component. Accept a string or capture the canonical string of a
`Stringable`. A family wanting a domain object can reconstruct it explicitly,
for example with `CustomerId::fromString($id)`. The [Mapper](../mapping/README.md)
can continue to hydrate event payloads. Its configuration cannot change routing
identity. A PHP tag class rename with unchanged routes leaves pending work readable.

For the prototype, encode each list as compact JSON with `JSON_THROW_ON_ERROR`
and a fixed element order. Keep the family name separate. Preserve identifiers
as strings, including `"01"`, `"1"` and `""`. PHP converts some numeric string
array keys to integers, so pass lists of values to handlers and index internal
maps by the encoded tuple. Avoid delimiter concatenation, which conflates
`["a:b","c"]` and `["a","b:c"]`.

Use the full (family, key, scope) identity for scope locks, local cursors and
deduplication within a wave. Preserve each pending receipt when combining
requests. The existing [PostgreSQL store](../../src/CacheRefresh/Postgres/PostgresCacheRefresh.php)
and [in-memory store](../../src/CacheRefresh/Runtime/InMemoryCacheRefresh.php)
index local progress by family and tag. An adapter could encode key and scope
together in that tag. Switching encodings needs a migration or a fresh family
with a new materialization. Mixed writers locking different encodings of the
same target would lose mutual exclusion.

### 1. Recalculate revenue for a batch of customers

A producer calls `$tags->invalidate(new CustomerOrders($customerId))`. The
single-instance family selects one property as its scope. The compiler can
validate that selector and generate the extraction without serializing the tag.

```php
final readonly class CustomerOrders
{
    public function __construct(public CustomerId $customerId) {}
}

#[CacheFamily(name: 'customer_revenue', synchronous: true)]
final readonly class CustomerRevenue
{
    public function __construct(
        private OrderQueries $orders,
        private RevenueRows $rows,
    ) {}

    /** @param non-empty-list<string> $ids */
    #[RefreshOn(CustomerOrders::class, by: 'customerId')]
    public function refresh(array $ids): void
    {
        $totals = $this->orders->totalsByCustomer($ids);

        foreach ($ids as $id) {
            $this->rows->put($id, $totals[$id] ?? 0);
        }
    }
}
```

Here `CustomerId` implements `Stringable`. For inputs A, A, B in one wave, the family receives A and B once each and
loads totals in one query. Removing A's last order writes zero. If an order
moves from A to B, the producer invalidates both identities. The calculation
runs under scope locks after the source flush. Changing the mode to asynchronous
uses the same method in a worker. This family only handles targeted requests.
Populating it from existing orders requires seeding tags or adding a traversal.

### 2. Feed that cache from a projection

```php
#[Projection(name: 'orders', partitionBy: 'customerId', synchronous: false)]
final readonly class Orders
{
    public function __construct(
        private OrderRows $orders,
        private Invalidations $tags,
    ) {}

    #[ProjectionHandler]
    public function placed(OrderPlaced $event): void
    {
        $this->orders->insert($event);
        $this->tags->invalidate(new CustomerOrders($event->customerId));
    }

    #[ProjectionHandler]
    public function cancelled(OrderCancelled $event): void
    {
        $this->orders->remove($event->customerId, $event->orderId);
        $this->tags->invalidate(new CustomerOrders($event->customerId));
    }
}
```

Both event types route to the same customer partition. Deduplicate refresh
requests, preserving every event and its order. Only applied events reach the
handlers, including during reconstruction. The projection adapter owns replay
and checkpoint interpretation. The application supplies neither a route nor
a traversal for the projection.

```text
Transaction 1   Append placed(A), cancelled(A) and commit a request for orders/A
Transaction 2   Worker replays both events and flushes order rows
                Two CustomerOrders(A) tags resolve to one revenue scope
                Recalculate from the flushed rows and write zero for A
                Commit both views, replay progress and request consumption
```

This trace assumes A has no other orders and both events fit in the batch.
Revenue is synchronous with the projection write. The original append can
return while both views are stale. A revenue failure rolls back transaction 2.
If a traversal splits those events across pages, readers may observe the
intermediate revenue. Applications requiring complete history before exposure
need a separate publication rule.

### 3. Route evidence and requirements to eligibility

After buffering source rows, the source projection emits
`SubjectEvidence(account, subject)` on addition or withdrawal and
`QualificationRequirements(account, qualification)` on definition. The proposed
eligibility family takes over the account lookup and work selection currently
in [SourceProjection::flush()](../../examples/compliance/src/SourceProjection.php).

```php
#[CacheFamily(name: 'compliance_eligibility', synchronous: false)]
final readonly class Eligibility
{
    public function __construct(
        private QualificationQueries $qualifications,
        private ReferenceQueries $reference,
        private EligibilityRows $rows,
    ) {}

    /** @param non-empty-list<QualificationRequirements> $tags */
    #[Route(QualificationRequirements::class)]
    public function requirements(array $tags): iterable
    {
        foreach ($tags as $tag) {
            yield RefreshTarget::traversal(key: [$tag->account, $tag->qualification]);
        }
    }

    /** @param non-empty-list<SubjectEvidence> $tags */
    #[Route(SubjectEvidence::class)]
    public function evidence(array $tags): iterable
    {
        $subjects = [];
        foreach ($tags as $tag) {
            $subjects[$tag->account][] = $tag->subject;
        }

        $accounts = array_map('strval', array_keys($subjects));
        foreach ($this->qualifications->forAccounts($accounts) as [$account, $qualification]) {
            foreach ($subjects[$account] as $subject) {
                yield RefreshTarget::scope(key: [$account, $qualification], scope: $subject);
            }
        }
    }

    public function refreshScopes(ScopeRefresh $batch): void
    {
        [$account, $qualification] = $batch->key;
        $rows = $this->reference->tagged($account, $qualification, $batch->scopes);
        $this->rows->reconcile($account, $qualification, $rows);
    }

    public function traverse(TraversalContext $pass): TraversalResult
    {
        [$account, $qualification] = $pass->key();
        $page = $this->reference->page($account, $qualification, $pass->cursor(), $pass->batchSize() + 1);
        $more = count($page) > $pass->batchSize();
        if ($more) {
            array_pop($page);
        }
        $this->rows->reconcile($account, $qualification, $page);
        if (!$more) {
            $this->rows->markReady($account, $qualification);
        }

        return new TraversalResult($more ? $page[array_key_last($page)]['subject_id'] : null, $more);
    }
}
```

The example keeps [the existing queries](../../examples/compliance/src/ReferenceQueries.php)
and assumes asynchronous worker exclusion per instance. With synchronous
corrections, first discover candidate IDs, lock the scopes, then reread their
values before reconciliation. A page computed before locking can be stale.
The final page marks initial construction complete, including an empty page.

Suppose account A has Q1, account B has Q3 and one source batch defines Q2
for A and withdraws evidence for subject S in A. After the source flush, one
lookup returns Q1 and Q2 for A. Ensure both instances exist before dispatching
the following distinct requests in any route registration order.

| Key | Operation |
| --- | --- |
| (A, Q1) | Refresh S |
| (A, Q2) | Refresh S |
| (A, Q2) | Traverse |

Q3 receives no request. The traversal and correction for Q2 remain independent.

### What the runtime must supply

- Compile subscriptions by tag class. Use a property selector for `RefreshOn`
  and a batch of explicit targets for `Route`. Both feed the same executor.
- Use the same target encoding across producers and workers. Test a producer
  restart, equivalent value objects, numeric strings, composite keys and a
  pending request after renaming its producer tag.
- Group targeted requests by family and key, then deduplicate by scope within
  that group. A void result leaves cursors unchanged. An incremental adapter
  can return local cursor updates and request a follow-up traversal.
- Flush each wave's materializations before resolving dependent lookups. Keep
  uncommitted tags, cursor updates and writes in the same transaction. Limit
  receipts to requests captured during the operation, as described in the
  [pilot decision](../adr/0006-cache-families.md#transaction-and-concurrency-rules).

## Optional producer for MappedTable

Start with explicit tags and EventStore routing. An optional integration can
later derive the same tags from [coordinated row writes](../stored-state/mapped-table.md#coordinated-flush).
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

## Checks before replacing the current implementation

- Replay a mixed journal with missing identifiers, late commits and targeted
  refresh during backfill. Verify ordering and absence of duplicate applications.
- Race a traversal with a synchronous update of the same scope. Verify rollback
  of output, progress and downstream invalidations on failure.
- Measure rebuild duration and targeted request latency during a backlog with
  one worker per projection. Faster flushes alone cannot establish throughput.
- Plan migration for existing split projections. A single checkpoint cannot
  simply take the furthest position across ranges with different progress.

## First implementation measurements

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

The migration rehearsal created an isolated schema with the old QueryStreams
definition, appended an event with the old writer, applied the generated
schema diff and appended another event with the new writer. A dimension query
returned both events in order. The transaction was rolled back after the check.
