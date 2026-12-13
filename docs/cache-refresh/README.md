# Cache refresh

A work has an ID, a family, a key interpreted by that family and one nullable binary cursor. One worker executes one batch for a work at a time. Different works can advance independently. Producers resolve the affected works and supply optional text tags. A whole-work invalidation starts a traversal. A tagged invalidation brings only the scopes named by its tags up to date.

The pair `(family, work_key)` identifies a work. Families choose their key format. A producer calls `routingWorks($families)` inside its source transaction and interprets the returned work keys to choose its invalidation targets. PostgreSQL takes shared family locks, then reads the layout in a second statement. A producer waiting for a split or merge sees the committed successor works. To change the layout, acquire the exclusive lock on the same family and call `replace()` with the retiring IDs. Its callback receives opaque cursors indexed by their work keys and supplies the successor keys and cursors. If the retiring works have pending tags, supply a callback that maps each tag to one successor key. Those requests carry their receipts and retry information to that successor. Each successor receives a fresh ID and an initial traversal in the same transaction.

For a family whose works are never replaced, `registeredWorks($families)` reads
their identities without acquiring layout locks. Projections use this lookup
for their single work. Continue to use `routingWorks()` for changeable layouts.

## PostgreSQL setup

Configure the connections used by producers and workers with `READ COMMITTED`. The application owns this setting. CacheRefresh relies on a fresh snapshot after lock acquisition.

Install `ultra/cache-refresh-postgres` and include [PostgresCacheRefreshSchema::definition()](../../src/CacheRefresh/Postgres/PostgresCacheRefreshSchema.php) in the application's migrations. For manual setup, execute its `createStatements()` on the target connection. Use the same DBAL connection for the refresh store and the handler's materialized writes. Use the producer's source connection to record invalidations in its write transaction.

Register a handler per family. Implement [TargetedRefresh](../../src/CacheRefresh/Runtime/TargetedRefresh.php)
for tagged requests, [Traversal](../../src/CacheRefresh/Runtime/Traversal.php) for whole works or
[RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php) for both.
For targeted-only families, activate with `schedule: false` and send only tagged requests.
A request for an unsupported operation fails the batch.

```php
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;

$cache = new PostgresCacheRefresh($connection);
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

A staged deployment can register a work and drain just its family before starting regular processing. Once older producers have stopped, record a final whole-work invalidation if they could write source changes without recording invalidations. The handler must be able to reconcile those changes from its source. Use tagged invalidations for specific scopes when the source provides those tags.

To upgrade from queue-driven refresh, stop the old producers and consumers before migrating. Preserve `cache_refresh_work` and `cache_refresh_request`, including cursors and retry deadlines. Drop `cache_refresh_wake` (it references work IDs) and the obsolete `offline` column on `cache_refresh_work`. Retire pending deliveries addressed to the former refresh handler in the `cache-refresh` queue. Start the new producers and invoke the worker against the preserved requests.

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
#[RefreshOn(CustomerOrders::class, by: 'customerId')]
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
`RefreshOn` captures the selected public string or Stringable property as text
at emission. Multiple subscriptions can consume the same tag. The default mode is
asynchronous. To override a family at container compilation, set the parameter
`ultra.cache_refresh.modes` to a map such as `['customer_revenue' => 'asynchronous']`.
Projections retain their [own settings](../projections/README.md#default-projection-mode).

For a lookup or a composite key, put `#[Route(Tag::class)]` on a public instance method
taking one array of tags and returning iterable [RefreshTarget](../../src/CacheRefresh/Runtime/RefreshTarget.php)
values. The method receives a batch after the producing writes. Use final readonly
tags with plain string properties for these deferred routes. Keep route methods
read-only and serialize changes that can affect the same lookup. See the
[Compliance routes](../../examples/compliance/src/Refresh/EligibilityRefresh.php).

- `RefreshTarget::scope([$account, $qualification], $subject)` requests a correction.
- `RefreshTarget::traversal([$account, $qualification])` schedules a worker pass
  even for a synchronous family. A correction during a build stays independent.

Use a consistent ordered list of strings for each family's key. A single-instance
family uses the empty list. Handlers receive its compact JSON encoding in `$batch->key`
or `$pass->key`. Scopes are text. The backend registers missing instances in the
source transaction. Durable requests contain resolved identities. A worker can process
them after a tag class rename without repeating the routing query.

Declare outgoing tag classes on a consuming cache with `emits: [OtherTag::class]`.
Compilation rejects cycles across typed families, including asynchronous ones.
An undeclared emission from such a family fails its batch. Low-level calls to the
request store remain the caller's responsibility.

## Producer

Submit all affected work/tag pairs in one call. Use `invalidateInTransaction()` inside the source transaction and let failures roll back that transaction. Use `invalidate()` for a standalone operation or to isolate an invalidation failure with a savepoint inside an existing PostgreSQL transaction. Tags are canonical UTF-8 PostgreSQL text values. The family chooses the encoding. Omitting the tag or passing null invalidates the whole work.

```php
$cache->invalidateInTransaction([
    ['work' => 'daily', 'tag' => json_encode(['username' => 'Alice', 'day' => '2026-12-03'], JSON_THROW_ON_ERROR)],
]);
```

One SQL statement appends the distinct pairs. A worker can discover those requests as soon as the source transaction commits.

## Refresh after source writes

With the standard Symfony Projection and UnitOfWork extensions, the application
runner flushes its ordered source group, then [RefreshUnitOfWork](../../src/CacheRefresh/Runtime/RefreshUnitOfWork.php)
in the same transaction. Source priorities apply within the first group. A pending
refresh alone triggers the flush. For standalone use, place this adapter last in
the [application composite](../transactions/README.md) or call `$cache->pending()->flush()`
in the source transaction and clear the queue on abandonment.

The [queue](../../src/CacheRefresh/Runtime/RefreshQueue.php) accepts resolved work IDs.
For example, given an already registered work and a targeted handler, choose one of
these routes for its scopes.

```php
$queue = $cache->pending();
$executor = new RefreshExecutor($cache, $family, $key, $handler);
$queue->enqueue($workId, [$subject], synchronous: $executor);
```

Omit the executor to persist a tagged worker request. Use the same backend, registered
family and key for the executor and the work ID. Reuse one executor per work during
a wave. Keep the work layout stable until commit. Direct calls to `invalidate()`
still record asynchronous requests immediately.

When routing depends on rows being written, use `$queue->afterWrites($resolve)`.
Capture the changed identifiers by value. The callback runs after the producing
writes and can enqueue the scopes found by a lookup. With the standard Symfony
integration, [mapped tables assigned to `projection`](../projections/README.md#mapped-row-sets-in-symfony)
flush and clear after each cache calculation, before saving progress. The same buffer
is reused sequentially by projections and families. Standalone handlers must finish
their writes in the caller's transaction or register a runner with `materializeWith()`.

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

By default, locks and local progress belong to `(family, work key, scope)`. The storage
tag encodes the JSON pair `[key, scope]`. Replacing a key leaves its progress behind.
If a scope must follow layout changes, implement [FamilyWideScopes](../../src/CacheRefresh/Runtime/FamilyWideScopes.php).
This uses the raw scope as the storage tag across the family. Existing handlers with
raw cursors must opt into this convention or migrate their cursor rows before switching.
Stop writers using the old lock identity before changing conventions.

Set `scheduleTraversal: true` to request a traversal. The worker schedules it if
none is pending for that work. A receipt for the tag becomes ready when the targeted
writes commit. The resulting traversal carries no tag receipt. A caller that applies
targeted writes directly in its source transaction can use `scheduleTraversals()`
to record untracked traversal requests. This producer operation can run alongside
the worker and always records the signal.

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

Workers carry receipt associations through traversal continuations and transfer them to
successor works on replacement. The selected family is ready when its last associated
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

The in-memory worker opens a batch transaction only after finding eligible work. If the
queue is empty or the worker's filters exclude all pending work, `processOne()` returns
false without opening a transaction, including when its transaction manager delegates to DBAL.

## Worker and recovery

The worker selects the oldest eligible request among its configured families, skipping works locked by other workers. An optional family argument restricts `processOne()` and `drain()`. If no configured work is ready and unlocked, `processOne()` returns false and `drain()` exits. Invoke the worker again to pick up later commits, unlocked works and retries whose deadline has passed.

The worker locks one work for the duration of a batch. For a traversal it calls `traverse($pass)`. The returned cursor may contain arbitrary bytes, including an empty string. The handler chooses whether to keep it even when the pass completes. Returning `more: true` puts a continuation at the back of the pending requests. A whole-work invalidation arriving during a pass waits for that pass to finish.

For tagged requests the worker takes a bounded batch, deduplicates tags and calls `refreshScopes($batch)`. This leaves the traversal cursor intact. The oldest eligible request for the work chooses the next batch kind. A traversal and targeted corrections can take turns. Each batch commits its materialized output, consumed requests and cursors together when the worker owns the transaction. If a caller already owns a transaction, batches join it through savepoints and their locks remain held until the caller commits. The [daily counter fixture](../../src/CacheRefresh/Tests/DailyCounts.php) shows both operations for a counter per user and day.

A handler exception rolls the batch back to a savepoint. Failed requests retain their diagnostic, failure count and retry deadline, with exponential delays from one second to a cap of 256 seconds. Failed inputs retry individually. Other eligible scopes can proceed, and fresh invalidations of a failed scope observe its delay. `processOne()` returns true for a deferred attempt and `drain()` counts it. Infrastructure errors that prevent updating the request propagate to the caller.

See the [PostgreSQL guarantee suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php) for the transaction, concurrency and recovery cases.

## Removing live refresh storage

Stop old producers and workers before upgrading from a release that supports live writes.
Retire the old synchronous works and their requests. Recreate those caches with fresh work
identities and materializations so their workers can rebuild from the source. Preserve existing
asynchronous work IDs, cursors, and requests. After retiring those works, use the existing Schema
migration history to generate the storage changes:

```bash
bin/console ultra:schema:generate remove-live-refresh-storage --allow-destructive
```

Review the generated SQL, which drops `cache_refresh_phase` before removing `phase`. The diff also
removes obsolete columns such as `signature` when present in the existing snapshot. See
[Schema migration generation and application](../schema/README.md#generate-a-migration).
