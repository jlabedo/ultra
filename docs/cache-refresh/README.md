# Cache refresh

A work has an ID, a family, a key interpreted by that family and one nullable binary cursor. One worker executes one batch for a work at a time. Different works can advance independently. Producers resolve the affected works and supply optional text tags. A whole-work invalidation starts a traversal. A tagged invalidation requests a complete recalculation of that scope.

The pair `(family, work_key)` identifies a work. Families choose their key format. An asynchronous producer calls `routingWorks($families)` inside its source transaction and interprets the returned work keys to choose its invalidation targets. PostgreSQL takes shared family locks, then reads the layout in a second statement. A producer waiting for a split or merge sees the committed successor works. Producers that decide between a building invalidation and a live write use `works()` to synchronize with cutover. An optional list of exact work keys narrows that lookup. To change the layout, acquire the exclusive lock on the same family and call `replace()` with the retiring IDs. Its callback receives opaque cursors indexed by their work keys and supplies the successor keys and cursors. Replacement supports unsigned building works with whole-work signals. Each successor receives a fresh ID, a whole-work invalidation and a wake in the same transaction. Deliveries for retired IDs are harmless.

## Deploy a new family offline

With the PostgreSQL console services installed, run the backfill from the new deployment before enabling its producers. Give the family name. The handler implements `OfflineRefreshWork::initialWorks()` to declare the initial work IDs by key. Projections supply this mapping automatically.

```bash
bin/console ultra:cache-refresh:backfill projection:orders
bin/console ultra:cache-refresh:activate projection:orders
```

Backfill processes history and tagged invalidations directly, committing each page with its cursor. It leaves the shared queue untouched. Interrupt it and rerun it to resume. Producers that already know the family can record invalidations during this time. Backfill is for new offline families and refuses a family already using the queue.

Once the new workers can consume the family and the old writers have finished, activate it. Activation enables queued wakes and requests a final traversal for every work in one transaction. Repeating activation is harmless. A projection catches up from its journal cursor even when the previous deployment did not invalidate it. Other caches must support reconciliation from their source or have producers record every affected tag. Synchronous live cutover remains a separate operation.

## PostgreSQL setup

Configure the connections used by producers, workers and live activation with `READ COMMITTED`. The application owns this setting. CacheRefresh relies on a fresh snapshot after lock acquisition.

Install `ultra/cache-refresh-postgres` and include [PostgresCacheRefreshSchema::definition()](../../src/CacheRefresh/Postgres/PostgresCacheRefreshSchema.php) in the application's migrations. For manual setup, execute its `createStatements()` on the target connection. Configure the [ordinary async queue](../message-handling/async.md) and its schema. Use the same DBAL connection for the refresh store, the transactional queue sender and the handler's materialized writes. Use the PostgreSQL sender directly so enqueue failures roll back the cache operation.

Implement [RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php) for each family. Register the worker in the queue worker's handler container under its route (by default `RefreshWorker::class`).

```php
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\RefreshWorker;

$cache = new PostgresCacheRefresh($connection, $queue);
$container->set(RefreshWorker::class, $cache->worker(['daily-counts' => $dailyCounts]));
$cache->activate('daily', 'daily-counts', 'all');
```

Activation records a whole-work invalidation and its wake atomically. It returns true on first registration. Repeated activation of the same identity returns false and preserves progress. The producer may use `works($family)` inside its write transaction to read IDs and keys under compatible routing locks.

With the PostgreSQL projection backend, inject `CacheRefresh` and tag each additional
`RefreshWork` service with `ultra.cache_refresh.work` and a unique `family` attribute.
Projection wakes and application refresh wakes use the logical PostgreSQL queue `cache-refresh`. Its worker can also consume ordinary messages in the same table. The [MessageHandling console command](../message-handling/async.md#consume-a-queue) consumes their deliveries with `bin/console ultra:queue:drain cache-refresh`. The
[Compliance example](../../examples/compliance/README.md) registers one work per
account and qualification and routes subject tags to those works.

## Producer

Submit all affected work/tag pairs in one call. Use `invalidateInTransaction()` inside the source transaction and let failures roll back that transaction. Use `invalidate()` for a standalone operation or to isolate an invalidation failure with a savepoint inside an existing PostgreSQL transaction. Tags are canonical UTF-8 PostgreSQL text values. The family chooses the encoding. Omitting the tag or passing null invalidates the whole work.

```php
$cache->invalidateInTransaction([
    ['work' => 'daily', 'tag' => json_encode(['username' => 'Alice', 'day' => '2026-12-03'], JSON_THROW_ON_ERROR)],
]);
```

One SQL statement appends distinct pairs and claims the wakes needed for the distinct works. Existing suitable wakes are shared until commit. Concurrent producers may create duplicate wakes. The cache enqueues ordinary messages for newly claimed wakes in the same transaction. Pass `wake: false` to record only the invalidations. A later `wake(['daily'])` schedules processing without adding another invalidation. There is no periodic poll.

## Worker and recovery

The worker locks the work for the duration of a batch. For a traversal it calls `refresh($key, $cursor)`. The returned cursor may contain arbitrary bytes, including an empty string. The work chooses whether to keep it even when the pass completes. Returning `more: true` puts a continuation at the back of the pending requests. A whole-work invalidation arriving during a pass waits for that pass to finish.

For tagged requests the worker takes a bounded batch, deduplicates tags and calls `refreshTags($key, $tags)`. This leaves the traversal cursor intact. The oldest eligible request chooses the next batch kind. A traversal and targeted corrections can take turns. Each page commits its materialized output, consumed requests and cursor together. When a traversal returns `more: true`, the worker keeps the current wake and starts a fresh page transaction, reacquiring the work lock and selecting the oldest eligible batch. Redelivery resumes from the committed cursor. After eight pages the worker yields so other works can run. Configure the budget with `maxPagesPerWake` on the worker factory or the Symfony container parameter `ultra.cache_refresh.max_pages_per_wake`. A caller-owned transaction limits the delivery to one page. The [daily counter fixture](../../src/CacheRefresh/Tests/DailyCounts.php) shows both operations for a counter per user and day.

At the page limit, after a tagged batch, on completion or after a recoverable failure, the worker deletes its wake before checking remaining requests. This waits for producers sharing it. A fresh statement sees their commits. Producers arriving during retirement claim another wake. Redelivery of an already retired ID is harmless.

A handler exception rolls the batch back to a savepoint. Failed requests retain their diagnostic, failure count and retry deadline. The cache schedules a delayed wake, with exponential delays from one second to a cap of 256 seconds. Failed inputs retry individually. Other eligible scopes can proceed, and fresh invalidations of a failed scope observe its delay. Queue delivery or infrastructure failures follow the queue's retry and dead-letter policy. Replay a quarantined delivery after restoring service.

See the [PostgreSQL guarantee suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php) for the transaction, concurrency and recovery cases.


## Synchronous source changes

`SynchronousCacheRefresh` extends `CacheRefresh` with explicit live activation. Historical catch-up is available in both modes. A work starts in `building`. [SourceChange](../../src/CacheRefresh/Runtime/SourceChange.php) groups a source mutation by work inside the source transaction. Pass the affected work identities, tags, a source-write callback and a live callback. CacheRefresh persists the source first, then invokes the live callback with the work key and records the building invalidations. Capture the source payload in the callback. A read model that rereads source tables must flush those writes before the source callback returns. Concurrent live producers must use updates suitable for the target rows.

```php
use Ultra\CacheRefresh\SourceChange;

$connection->transactional(fn() => (new SourceChange($cache))->apply(
    'daily-counts',
    ['all' => ['id' => 'daily', 'signature' => null, 'tags' => [$tag]]],
    $insertAction,
    fn(string $key) => $incrementDailyCount($key, $tag),
));
$cache->goLive('daily', $dailyCounts);
```

| Operation | PostgreSQL work-row lock | Result |
| --- | --- | --- |
| Source change | `FOR KEY SHARE` on matching works in ID order | A fresh statement reads the phase. Live writers remain concurrent. |
| Historical page | `FOR NO KEY UPDATE` on one work | Writes and cursor commit together. Producers can record invalidations during the page. |
| Cutover | `FOR UPDATE` on one work | Waits for previous source transactions and historical batches. Other works remain available. |

An explicit `refreshPage()` commits one historical batch and records a continuation when more pages remain. Cutover finishes the traversal, honors outstanding whole-work invalidations and tagged corrections including delayed retries, retires wake markers and publishes `live` in one transaction. Failure restores the building state, progress and pending requests. Repeated cutover of live work is idempotent. Low-level `invalidate()` on live work raises an error because it lacks the synchronous source payload.

The [in-memory backend](../../src/CacheRefresh/Runtime/InMemoryCacheRefresh.php) keeps pending work and phases in shared process storage. Its worker is driven by `processOne()`. Use the same `InMemoryStorage` and transaction manager for rollback across the source and derived data.
