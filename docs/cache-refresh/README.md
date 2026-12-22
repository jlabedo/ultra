# Cache refresh

Choose the refresh scope before scheduling work. A whole-work invalidation starts
a traversal from the work’s nullable binary cursor. Tagged invalidations update the
[scopes](../../GLOSSARY.md#refresh-scope) selected by the family.

- **Route a change** through [typed tags](#typed-invalidations) or submit [resolved work IDs](#producer).
- **Keep output atomic** with [source writes](#refresh-after-source-writes) and check [transaction ownership](#transaction-lifetime).
- **Read after writing** with a [receipt](#waiting-for-your-own-writes). To make progress in the caller, [run work while waiting](#running-refresh-work-while-waiting).
- **Operate a worker** using [PostgreSQL](#postgresql-setup) or [memory](#in-memory-worker). For failed batches, check [recovery](#worker-and-recovery).

## Work identity

The pair `(family, work_key)` identifies a fixed [RefreshInstance](../../src/CacheRefresh/Runtime/RefreshInstance.php).
Projections and [typed families](#typed-invalidations) use the same registration path.
A projection owns one instance. A business key can select an independent instance,
such as an account and qualification. Repeated registration preserves the cursor,
outstanding requests, retry deadlines and receipts.

## PostgreSQL setup

Configure the connections used by producers and workers with `READ COMMITTED`. The application owns this setting. CacheRefresh relies on a fresh snapshot after lock acquisition.

Install `ultra/cache-refresh-postgres` and include [PostgresCacheRefreshSchema::definition()](../../src/CacheRefresh/Postgres/PostgresCacheRefreshSchema.php) in the application's migrations. For manual setup, execute its `createStatements()` on the target connection. Use the same DBAL connection for the refresh store and the handler's materialized writes. Use the producer's source connection to record invalidations in its write transaction.

Register a handler per family. Implement [TargetedRefresh](../../src/CacheRefresh/Runtime/TargetedRefresh.php)
for tagged requests, [Traversal](../../src/CacheRefresh/Runtime/Traversal.php) for whole works or
[RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php) for both.
For targeted-only families, activate with `schedule: false` and send only tagged requests.
A request for an unsupported operation fails the batch.

Workers and producers use the existing `cache_refresh_work.initial_traversal`
column. Apply the updated PostgreSQL schema to install the partial index
`cache_refresh_unfinished` on `family` for rows where `initial_traversal <> 'done'`.
This lets workers check for unfinished instances without reading every completed one.
When enabling `dependsOn` on an existing installation, finish any initial
replays started by older workers first. Older workers could mark an ordinary
traversal as `done` after the first page. Deploy the same dependency configuration
to all workers. A nullable cursor alone cannot identify completed backfills.

```php
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;

$unitOfWork = new \Ultra\UnitOfWork\DbalUnitOfWork([], new \Ultra\Transaction\DbalTransactionManager($connection));
$cache = new PostgresCacheRefresh($unitOfWork);
$cache->activate('daily', 'daily-counts', 'all');
$worker = $cache->worker(['daily-counts' => $dailyCounts]);

$worker->processOne(); // One eligible batch
$worker->drain();      // All batches available to this worker
```

`activate()` returns true on first registration and records a whole-work invalidation by default. Pass `schedule: false` to register a work while leaving scheduling to the caller. Repeating registration with the same identity returns false and preserves progress.

The application decides when to run the worker. A daemon can call `processOne()` in a loop and wait between idle checks. A cron job can run `drain()`. With the PostgreSQL projection backend, inject `CacheRefresh` and tag each additional handler with `ultra.cache_refresh.work` and a unique `family` attribute. The Symfony worker is available as `RefreshWorker::class`, and the console command processes available batches and exits.

```bash
bin/console ultra:cache-refresh:drain
bin/console ultra:cache-refresh:drain daily-counts
```

Start with a fresh schema and empty materializations. This version changes work
identities and the local cursor primary key. Rebuild views from the source when
switching from an experimental layout. Seed targeted-only families explicitly.

The [Compliance example](../../examples/compliance/README.md) registers one work per account and qualification and routes subject tags to those works.

## Typed invalidations

Autoconfigure the consuming service with the standard Symfony Projection integration.
Inject [Invalidations](../../src/CacheRefresh/Runtime/Invalidations.php) into a command,
a projection or a cache handler. Call `$tags->invalidate(new CustomerOrders($customerId))`
inside application work or a calculation. The family chooses when to refresh.

```php
use Ultra\CacheRefresh\Attribute\CacheFamily;
use Ultra\CacheRefresh\Attribute\RefreshOn;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\TargetedRefresh;

final readonly class CustomerOrders
{
    public function __construct(public string $customerId) {}
}

#[CacheFamily('customer_revenue', synchronous: true)]
#[RefreshOn(CustomerOrders::class, scopeBy: 'customerId')]
final readonly class CustomerRevenue implements TargetedRefresh
{
    public function __construct(private RevenueRows $rows) {}

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->rows->recalculate($batch->identifiers());
        return new ScopeResult();
    }
}
```

The [compiler](../../src/CacheRefresh/Runtime/Symfony/CacheFamilyCompilerPass.php)
indexes subscriptions by exact tag class. A tag without a subscriber does nothing.
Multiple subscriptions can consume the same tag. The default mode is asynchronous.
To override a family at container compilation, set the parameter
`ultra.cache_refresh.modes` to a map such as `['customer_revenue' => 'asynchronous']`.
Projections retain their [own settings](../projections/README.md#default-projection-mode).

### Select instances and scopes

`RefreshOn` accepts a property name or an ordered, non-empty list of names for
each selector. Properties must be public, non-static, non-nullable strings or
`Stringable` values. Ultra preserves their text at emission, including leading zeros.
Only the tag may be positional. Name both selectors when present. Replace either
`#[RefreshOn(Change::class, 'id')]` or `#[RefreshOn(Change::class, by: 'id')]`
with `#[RefreshOn(Change::class, scopeBy: 'id')]`. The compiler rejects positional
selectors to prevent a correction from becoming a full traversal.

| Subscription | Work requested |
| --- | --- |
| `#[RefreshOn(PricesChanged::class)]` | Traverse the global instance |
| `#[RefreshOn(ShopChanged::class, instanceBy: 'shop')]` | Traverse the selected shop |
| `#[RefreshOn(CustomerOrders::class, scopeBy: 'customerId')]` | Correct one customer in the global instance |
| `#[RefreshOn(SaleChanged::class, instanceBy: 'shop', scopeBy: ['product', 'day'])]` | Correct one product and day in the selected shop |

Omitting `scopeBy` requires `Traversal` and schedules a worker pass, including for a
synchronous family. Providing `scopeBy` requires `TargetedRefresh`.

```php
#[CacheFamily('daily_sales')]
#[RefreshOn(SaleChanged::class, instanceBy: ['company', 'shop'], scopeBy: ['product', 'day'])]
final readonly class DailySales implements TargetedRefresh
{
    public function __construct(private SalesRows $rows) {}

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        [$company, $shop] = $batch->instanceParts();
        foreach ($batch->scopeParts() as [$product, $day]) {
            $this->rows->recalculate($company, $shop, $product, $day);
        }
        return new ScopeResult();
    }
}
```

`instanceParts()` on a batch or traversal returns the selected values in declaration
order, with `[]` for the global instance. Use `identifiers()` for a string scope
selector and `scopeParts()` for a list, even a one-element list. Keep the scope
format consistent across subscriptions to the same instance.

For cursor updates, iterate over `$batch->scopes` and read each composite identifier
with `$entry->parts()`. Return `$entry->withCursor($cursor)` in the updates.
During traversal, `$pass->lockScopes([[$product, $day]])` locks the same scope and
returns its cursor entry.

### Dynamic routes

For a lookup, put `#[Route(Tag::class)]` on a public instance method
taking one array of tags and returning iterable [RefreshTarget](../../src/CacheRefresh/Runtime/RefreshTarget.php)
values. The method receives a batch after the producing writes. Use final readonly
tags with plain string properties for these deferred routes. Keep route methods
read-only and serialize changes that can affect the same lookup. See the
[Compliance routes](../../examples/compliance/src/Refresh/EligibilityRefresh.php).

- `RefreshTarget::scope([$account, $qualification], $subject)` requests a correction.
- `RefreshTarget::traversal([$account, $qualification])` schedules a worker pass
  even for a synchronous family. A correction during a build stays independent.

Use the same order as in `RefreshOn` for instance and scope components.
`RefreshTarget::scope([$company, $shop], [$product, $day])` selects the same
correction as the daily sales example. The backend registers missing instances in the
source transaction. Durable requests contain resolved identities. A worker can process
them after a tag class rename without repeating the routing query.

Declare outgoing tag classes on a consuming cache with `emits: [OtherTag::class]`.
Compilation rejects cycles across typed families, including asynchronous ones.
An undeclared emission from such a family fails its batch. Low-level calls to the
request store remain the caller's responsibility.

### Build aggregates after a backfill

When a projection loads facts in pages, declare its projection name in
`dependsOn`. The worker waits for the last page before starting the aggregate
cache. Use `initialTraversal: true` to replace early corrections with one full
pass over the facts for each instance.

```php
#[CacheFamily('course_totals', dependsOn: ['course_source'], initialTraversal: true)]
#[RefreshOn(CourseChanged::class, scopeBy: 'courseId')]
final readonly class CourseTotals implements RefreshWork
{
    public function __construct(private CourseFacts $facts) {}

    public function traverse(TraversalContext $pass): TraversalResult
    {
        $this->facts->recalculateAll();
        return new TraversalResult(null, false);
    }

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->facts->recalculate($batch->identifiers());
        return new ScopeResult();
    }
}
```

`RefreshOn` captures the selected values at emission and releases the tag.
Ultra checks initial progress per instance before encoding composite scopes
or queuing corrections. Dynamic routes retain their tags until the lookup
discovers the affected instances.

For preloaded history, [register the projection](../projections/README.md#postgresql-asynchronous-projections)
before draining. The Symfony PostgreSQL worker and the in-memory projection consumer
can both process the source and aggregates in a single call.

```php
$projectionRefresh->activate('course_source');
$worker->drain();
```

- `dependsOn` controls when an asynchronous instance can start. Name one or more
  projections or cache families implementing `Traversal`. Each source must have
  at least one registered instance and **all** its registered instances must have
  committed their first traversal, even if they clear their cursor. Ensure those
  traversals are scheduled. Declaring a dependency never activates a source or
  emits an invalidation.
- The worker skips blocked requests and can process other eligible families.
  Locks, failed batches and retry deadlines can leave work queued when `drain()`
  returns. A family filter or a receipt wait does not expand to include upstream
  work. Receipts stay pending until the associated output commits.
- After the first successful batch of a dependent instance, its continuations
  and corrections run normally. Later source traversals, targeted requests and
  newly registered source instances do not pause it.
- `initialTraversal` controls which work is queued. Without it, ordinary corrections
  remain queued individually while waiting. Without `dependsOn`, a first traversal
  can start immediately. The compiler checks dependency names and rejects cycles
  separately from the graph of emitted tags.

Standalone callers supply the same map with `dependencies: ['course_totals' => ['course_source']]`
to `PostgresCacheRefresh::worker()` or `InMemoryCacheRefresh::processOne()`.

With `initialTraversal: true`, the first typed invalidation registers the instance and schedules one traversal.
Before the worker reserves it, further invalidations share that request and their
receipts follow it through retries and continuations. PostgreSQL holds a shared
work lock until source commit. If the worker already holds the work or has advanced
past the first page, Ultra queues corrections with their own receipts. They run
after the initial pass completes, even when it clears its cursor. Subsequent
traversals use normal scheduling. Direct requests bypass typed routing.

## Transaction lifetime

Inject the application's `DbalUnitOfWork` into `PostgresCacheRefresh`. The cache and worker
obtain their connection from that instance. Inside `run()`, the cache requests a transaction
before locking or writing. Locks last through intermediate flushes until the transaction
owner commits or rolls back. Outside `run()`, open a transaction before requesting locks.

Run the worker outside application work. It holds the work row lock in an outer transaction
and applies each batch inside a savepoint. The unit of work flushes there
and clears after each attempt. A failed flush rolls back the batch and leaves the worker
able to record the retry on the same connection.

## Producer

Submit all affected work/tag pairs in one call. Use `invalidateInTransaction()` inside the source transaction and let failures roll back that transaction. Use `invalidate()` for a standalone operation or to isolate an invalidation failure with a savepoint inside an existing PostgreSQL transaction. Tags are canonical UTF-8 PostgreSQL text values. The family chooses the encoding. Omitting the tag or passing null invalidates the whole work.

```php
$cache->invalidateInTransaction([
    ['work' => 'daily', 'tag' => json_encode(['username' => 'Alice', 'day' => '2026-12-03'], JSON_THROW_ON_ERROR)],
]);
```

One SQL statement appends the distinct pairs. A worker can discover those requests as soon as the source transaction commits.

## Refresh after source writes

With the standard Symfony Projection and UnitOfWork extensions,
[RefreshUnitOfWork](../../src/CacheRefresh/Runtime/RefreshUnitOfWork.php) runs last
in the [shared unit of work](../transactions/README.md#priority). It sees all source
writes, including those from low-priority participants. Pending tags alone trigger
a flush. For standalone use, register this participant last and pass the ordered
source participants as its second argument if calculations buffer writes.
Alternatively, call `$cache->pending()->flush()` inside the source transaction
and clear the queue on abandonment.

The [queue](../../src/CacheRefresh/Runtime/RefreshQueue.php) accepts resolved work IDs.
For example, given an already registered work and a targeted handler, choose one of
these routes for its scopes.

```php
$queue = $cache->pending();
$instance = new RefreshInstance($family, $key, $workId);
$executor = new RefreshExecutor($cache, $instance, $handler);
$queue->enqueue($workId, [$subject], synchronous: $executor);
```

Omit the executor to persist a tagged worker request. Use the same backend, registered
family and key for the executor and the work ID. Reuse one executor per work during
a wave. Direct calls to `invalidate()`
still record asynchronous requests immediately.

When routing depends on rows being written, use `$queue->afterWrites($resolve)`.
Capture the changed identifiers by value. The callback runs after the producing
writes and can enqueue the scopes found by a lookup. With the standard Symfony
integration, calculations use the [shared mapped row sets](../projections/README.md#mapped-row-sets-in-symfony).
After each synchronous calculation, the refresh participant flushes participants
with pending changes in source order. The enclosing unit clears them when the
scope ends. Standalone handlers must finish their writes in the caller's
transaction or register a callback with `materializeWith()`.

Each wave resolves callbacks, deduplicates scopes per work, persists asynchronous
requests and locks synchronous scopes before calculation. A handler's own requests
run in the next wave. The same scope can be refreshed again there. Keep dependencies
acyclic. The queue aborts after 64 waves in one flush. This limit cannot detect cycles
across durable worker requests.

Direct projection appends and worker batches drain isolated queues before returning.
A worker records child requests before scheduling its own continuation or follow-up
traversal. An error in a synchronous child rolls back the chain with its source.
PostgreSQL workers defer the original request for retry when the savepoint recovers.
A receipt captured around an application operation must include the flush. It does
not extend to asynchronous requests emitted by a later worker.

## Incremental refresh by tag

[RefreshExecutor](../../src/CacheRefresh/Runtime/RefreshExecutor.php) locks the requested
scopes and loads their progress in the caller's transaction. The handler receives a
[ScopeBatch](../../src/CacheRefresh/Runtime/ScopeBatch.php) with the work key, the global
cursor and one entry per distinct scope. Keys and scopes are text. Cursors are opaque
bytes, including the empty string. A missing cursor is null.

Finish all requested scopes before returning a [ScopeResult](../../src/CacheRefresh/Runtime/ScopeResult.php).
Return an empty result for a recount that needs no local progress. To save progress,
return a `ScopeCursor` for each changed scope. Omission preserves a cursor and an explicit
null removes it. Duplicate updates or changes outside the locked set fail the batch.
During `traverse($pass)`, call `$pass->lockScopes($scopes)` to read progress for scopes
discovered on the page. Return local changes alongside the global cursor and continuation
flag in [TraversalResult](../../src/CacheRefresh/Runtime/TraversalResult.php).

Each lock and local cursor belongs to `(work, tag)`. The work ID already identifies
the family and instance key, so the tag is the exact scope identifier. Scoped
progress references its registered work through a foreign key.

Producers that lock scopes before writing can pass the lock targets to
`ensureWorks($instances, $locks)`. PostgreSQL combines the lookup with lock
acquisition when all instances exist. Otherwise it registers missing instances
before locking. After acquiring the locks, `loadCursors($id, $tags)` reads
global and local progress together in a fresh snapshot. A worker already
holds the work lock and reads only local progress after locking the scopes.

Set `scheduleTraversal: true` to request a traversal. The worker schedules it if
none is pending for that work. A receipt for the tag becomes ready when the targeted
writes commit. The resulting traversal carries no tag receipt. A caller that applies
targeted writes directly in its source transaction can use `scheduleTraversals()`
to record untracked traversal requests. This producer operation can run alongside
the worker and always records the signal.

## Reading after a completed traversal

Inject [CacheRefresh](../../src/CacheRefresh/Runtime/CacheRefresh.php) and pass the work ID
to either check. Both backends require a registered work with a non-null traversal cursor.
An empty string counts as a cursor. Both checks return false for targeted-only families
and handlers that clear the cursor on completion.

- `isUpToDate()` requires **no outstanding request** for this work. Tagged corrections,
  new traversals, continuations and requests deferred for retry all block it.
- `hasCompletedTraversal()` only checks for outstanding continuations once a cursor
  exists. Use it when the last completed result is acceptable despite queued changes.

```php
if (!$cache->isUpToDate('daily')) {
    return null;
}

return $dailyTotals->count();
```

Check after the source unit of work has flushed and committed. The result covers
only invalidations recorded and visible for this work. It cannot detect unflushed
tags, changes that never triggered an invalidation or pending upstream work.
PostgreSQL runs each check in one query without locking the work. Another transaction
can commit between the check and the application read.
To wait for specific writes, use a [receipt](#waiting-for-your-own-writes).

## Waiting for your own writes

Use `$cache->tracking()` to capture invalidations produced by a synchronous operation.
With Symfony's projection integration, inject `Ultra\CacheRefresh\RefreshTracking`.
Choose the families before running the operation. Capture uses the application's existing
transaction and includes invalidations recorded during the unit-of-work flush. Wrap the
outer scope that performs the flush, and publish the receipt after the source transaction
commits. Capture returns the operation's result and a nullable receipt. The receipt is absent
when the operation records no matching invalidation.

```php
$execution = $tracking->capture(
    fn () => $mediator->send(new ShipOrder($orderId)),
    expect: ['order_summary', 'customer_orders'],
);

$header = $execution->receipt?->toString();
```

An HTTP write endpoint can return the token in a `Refresh-Receipt` header. On a subsequent
request, parse it with `RefreshReceipt::fromString()` and select the family appropriate for
that endpoint. The token expresses freshness. Apply the usual authorization to the resource
being read.

```php
use Ultra\CacheRefresh\RefreshReceipt;
use Ultra\CacheRefresh\RefreshWaitResult;

$result = $tracking->await(
    RefreshReceipt::fromString($header),
    timeoutMilliseconds: 0,
    only: ['order_summary'],
);

if (RefreshWaitResult::Reached === $result) {
    return $summaries->get($orderId);
}
```

Omit `only` to wait for every captured family. A family listed in `expect` that received
no invalidation adds no wait. `only` must select families declared in the receipt. An invalid
token format or selection raises `InvalidArgumentException`. A syntactically valid token with
no committed receipt returns `Unknown`. `TimedOut` means selected work is still pending,
including work deferred for retry. A timeout of zero checks once. Wait outside the source
transaction and read the view from a connection that can see the worker's commit.

Workers carry receipt associations through traversal continuations. The selected family is ready when its last associated
request commits its materialized output. Other requests can remain pending in that family.
PostgreSQL receipts survive process restarts and remain reusable while their rows are retained.
The [Symfony in-memory integration](../testing/in-memory.md#running-projection-workers) shares
the backend between projections, application refreshes, and receipt tracking. Receipts persist
within the same `InMemoryStorage` session.
Generate and apply the CacheRefresh schema migration before deploying this version.
The application can retire old receipts from `cache_refresh_receipt` according to its
HTTP token retention policy. Retired tokens return `Unknown`.

### Running refresh work while waiting

PostgreSQL applications can opt in by obtaining the tracking instance from a configured
worker. In Symfony, inject `Ultra\CacheRefresh_Postgres\RefreshWorker` in the process that
should help run refresh work.

```php
$tracking = $worker->tracking();
$result = $tracking->await(
    RefreshReceipt::fromString($header),
    timeoutMilliseconds: 50,
    only: ['order_summary'],
);
```

This instance shares capture scopes with `$cache->tracking()`, which continues to wait
passively. Use the same `await()` after the source commit or in a later HTTP request.
A ready receipt and a zero timeout each use one status read. With a positive budget, an
outstanding receipt lets the worker attempt eligible batches on works linked to the
selected families. The worker preserves batch order on each work, including any earlier
traversal. Only families configured on that worker can run locally.

If another worker holds the work lock or a retry is deferred, the caller polls as usual.
Each local batch uses the same transaction, locking and retry rules as the dedicated worker.
The timeout controls when another batch may start. A batch that has already started can
finish after the deadline. Size batches for the latency expected of the calling process.

## In-memory worker

The [in-memory worker](../../src/CacheRefresh/Tests/InMemoryCacheRefreshTest.php) opens a batch transaction only after finding eligible work. If the
queue is empty or the worker's filters exclude all pending work, `processOne()` returns
false without opening a transaction, including when its transaction manager delegates to DBAL.

## Worker and recovery

The worker selects the oldest eligible request among its configured families, skipping works locked by other workers. An optional family argument restricts `processOne()` and `drain()`. If no configured work is ready and unlocked, `processOne()` returns false and `drain()` exits. Invoke the worker again to pick up later commits, unlocked works and retries whose deadline has passed.

### Traversal and targeted batches

The worker locks one work for the duration of a batch. For a traversal it calls `traverse($pass)`. The returned cursor may contain arbitrary bytes, including an empty string. The handler chooses whether to keep it even when the pass completes. Returning `more: true` puts a continuation at the back of the pending requests. A whole-work invalidation arriving during a pass waits for that pass to finish.

For tagged requests the worker takes a bounded batch, deduplicates tags and calls `refreshScopes($batch)`. This leaves the traversal cursor intact. The oldest eligible request for the work chooses the next batch kind. A traversal and targeted corrections can take turns. Each batch commits its materialized output, consumed requests and cursors together when the worker owns the transaction. If a caller already owns a transaction, batches join it through savepoints and their locks remain held until the caller commits. The [daily counter fixture](../../src/CacheRefresh/Tests/DailyCounts.php) shows both operations for a counter per user and day.

### Deferred failures

A handler exception rolls the batch back to a savepoint. Failed requests retain their diagnostic, failure count and retry deadline, with exponential delays from one second to a cap of 256 seconds. Failed inputs retry individually. Other eligible scopes can proceed, and fresh invalidations of a failed scope observe its delay. `processOne()` returns true for a deferred attempt and `drain()` counts it. Infrastructure errors that prevent updating the request propagate to the caller.

See the [PostgreSQL guarantee suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php) for the transaction, concurrency and recovery cases.
