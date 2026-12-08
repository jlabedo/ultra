# Cache refresh

A work has an ID, a family, a key interpreted by that family and one nullable binary cursor. One worker executes one batch for a work at a time. Different works can advance independently. Producers resolve the affected works and supply optional text tags. A whole-work invalidation starts a traversal. A tagged invalidation requests a complete recalculation of that scope.

The pair `(family, work_key)` identifies a work. Families choose their key format. An asynchronous producer calls `routingWorks($families)` inside its source transaction and interprets the returned work keys to choose its invalidation targets. PostgreSQL takes shared family locks, then reads the layout in a second statement. A producer waiting for a split or merge sees the committed successor works. Producers that decide between a building invalidation and a live write use `works()` to synchronize with cutover. An optional list of exact work keys narrows that lookup. To change the layout, acquire the exclusive lock on the same family and call `replace()` with the retiring IDs. Its callback receives opaque cursors indexed by their work keys and supplies the successor keys and cursors. Replacement supports unsigned building works with whole-work signals. Each successor receives a fresh ID and a whole-work invalidation in the same transaction.

## PostgreSQL setup

Configure the connections used by producers, workers and live activation with `READ COMMITTED`. The application owns this setting. CacheRefresh relies on a fresh snapshot after lock acquisition.

Install `ultra/cache-refresh-postgres` and include [PostgresCacheRefreshSchema::definition()](../../src/CacheRefresh/Postgres/PostgresCacheRefreshSchema.php) in the application's migrations. For manual setup, execute its `createStatements()` on the target connection. Use the same DBAL connection for the refresh store and the handler's materialized writes. Use the producer's source connection to record invalidations in its write transaction.

Implement [RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php) for each family and configure the worker with its handlers.

```php
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;

$cache = new PostgresCacheRefresh($connection);
$cache->activate('daily', 'daily-counts', 'all');
$worker = $cache->worker(['daily-counts' => $dailyCounts]);

$worker->processOne(); // One eligible batch
$worker->drain();      // All batches available to this worker
```

Activation records a whole-work invalidation. It returns true on first registration. Repeated activation of the same identity returns false and preserves progress. The producer may use `works($family)` inside its write transaction to read IDs and keys under compatible routing locks.

The application decides when to run the worker. A daemon can call `processOne()` in a loop and wait between idle checks. A cron job can run `drain()`. With the PostgreSQL projection backend, inject `CacheRefresh` and tag each additional `RefreshWork` service with `ultra.cache_refresh.work` and a unique `family` attribute. The Symfony worker is available as `RefreshWorker::class`, and the console command processes available batches and exits.

```bash
bin/console ultra:cache-refresh:drain
bin/console ultra:cache-refresh:drain daily-counts
```

A staged deployment can register a work and drain just its family before starting regular processing. Once older producers have stopped, record a final whole-work invalidation if they could write source changes without recording invalidations. The handler must be able to reconcile those changes from its source. Use tagged invalidations for specific scopes when the source provides those tags.

To upgrade from queue-driven refresh, stop the old producers and consumers before migrating. Preserve `cache_refresh_work` and `cache_refresh_request`, including cursors and retry deadlines. Drop `cache_refresh_wake` (it references work IDs) and the obsolete `offline` column on `cache_refresh_work`. Retire pending deliveries addressed to the former refresh handler in the `cache-refresh` queue. Start the new producers and invoke the worker against the preserved requests.

The [Compliance example](../../examples/compliance/README.md) registers one work per account and qualification and routes subject tags to those works.

## Producer

Submit all affected work/tag pairs in one call. Use `invalidateInTransaction()` inside the source transaction and let failures roll back that transaction. Use `invalidate()` for a standalone operation or to isolate an invalidation failure with a savepoint inside an existing PostgreSQL transaction. Tags are canonical UTF-8 PostgreSQL text values. The family chooses the encoding. Omitting the tag or passing null invalidates the whole work.

```php
$cache->invalidateInTransaction([
    ['work' => 'daily', 'tag' => json_encode(['username' => 'Alice', 'day' => '2026-12-03'], JSON_THROW_ON_ERROR)],
]);
```

One SQL statement appends the distinct pairs. A worker can discover those requests as soon as the source transaction commits.

## Worker and recovery

The worker selects the oldest eligible request among its configured families, skipping works locked by other workers. An optional family argument restricts `processOne()` and `drain()`. If no configured work is ready and unlocked, `processOne()` returns false and `drain()` exits. Invoke the worker again to pick up later commits, unlocked works and retries whose deadline has passed.

The worker locks one work for the duration of a batch. For a traversal it calls `refresh($key, $cursor)`. The returned cursor may contain arbitrary bytes, including an empty string. The handler chooses whether to keep it even when the pass completes. Returning `more: true` puts a continuation at the back of the pending requests. A whole-work invalidation arriving during a pass waits for that pass to finish.

For tagged requests the worker takes a bounded batch, deduplicates tags and calls `refreshTags($key, $tags)`. This leaves the traversal cursor intact. The oldest eligible request for the work chooses the next batch kind. A traversal and targeted corrections can take turns. Each batch commits its materialized output, consumed requests and cursor together when the worker owns the transaction. If a caller already owns a transaction, batches join it through savepoints and their locks remain held until the caller commits. The [daily counter fixture](../../src/CacheRefresh/Tests/DailyCounts.php) shows both operations for a counter per user and day.

A handler exception rolls the batch back to a savepoint. Failed requests retain their diagnostic, failure count and retry deadline, with exponential delays from one second to a cap of 256 seconds. Failed inputs retry individually. Other eligible scopes can proceed, and fresh invalidations of a failed scope observe its delay. `processOne()` returns true for a deferred attempt and `drain()` counts it. Infrastructure errors that prevent updating the request propagate to the caller.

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

An explicit `refreshPage()` commits one historical batch and records a continuation when more pages remain. Cutover finishes the traversal, honors outstanding whole-work invalidations and tagged corrections including delayed retries and publishes `live` in one transaction. Failure restores the building state, progress and pending requests. Repeated cutover of live work is idempotent. Low-level `invalidate()` on live work raises an error because it lacks the synchronous source payload.

The [in-memory backend](../../src/CacheRefresh/Runtime/InMemoryCacheRefresh.php) keeps pending work and phases in shared process storage. Its worker is driven by `processOne()`. Use the same `InMemoryStorage` and transaction manager for rollback across the source and derived data.
