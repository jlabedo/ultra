# Cache refresh

A work has an ID, a family, a key interpreted by that family and one nullable binary cursor. One worker executes one batch for a work at a time. Different works can advance independently. Producers resolve the affected works and supply optional text tags. A whole-work invalidation starts a traversal. A tagged invalidation requests a complete recalculation of that scope.

## PostgreSQL setup

Install `ultra/cache-refresh-postgres` and apply the [schema](../../src/CacheRefresh/Postgres/schema.sql) once in the application's PostgreSQL schema. Configure the [ordinary async queue](../message-handling/async.md) and its schema. Use the same DBAL connection for the refresh store, the transactional queue sender and the handler's materialized writes. Use the PostgreSQL sender directly so enqueue failures roll back the cache operation.

Implement [RefreshWork](../../src/CacheRefresh/Runtime/RefreshWork.php) for each family. Register the worker in the queue worker's handler container under its route (by default `RefreshWorker::class`).

```php
use Ultra\CacheRefresh_Postgres\PostgresCacheRefresh;
use Ultra\CacheRefresh_Postgres\RefreshWorker;

$cache = new PostgresCacheRefresh($connection, $queue);
$container->set(RefreshWorker::class, $cache->worker(['daily-counts' => $dailyCounts]));
$cache->activate('daily', 'daily-counts', 'all');
```

Activation records a whole-work invalidation and its wake atomically. Repeated activation of the same identity preserves progress. The producer may use `works($family)` inside its write transaction to read IDs and keys under compatible routing locks.

## Producer

Submit all affected work/tag pairs in one call inside the transaction that changes the source. Tags are canonical UTF-8 PostgreSQL text values. The family chooses the encoding. Omitting the tag or passing null invalidates the whole work.

```php
$cache->invalidate([
    ['work' => 'daily', 'tag' => json_encode(['username' => 'Alice', 'day' => '2026-12-03'], JSON_THROW_ON_ERROR)],
]);
```

One SQL statement appends distinct pairs and claims the wakes needed for the distinct works. Existing suitable wakes are shared until commit. Concurrent producers may create duplicate wakes. The cache enqueues ordinary messages for newly claimed wakes in the same transaction. Pass `wake: false` to record only the invalidations. A later `wake(['daily'])` schedules processing without adding another invalidation. There is no periodic poll.

## Worker and recovery

The worker requires PostgreSQL READ COMMITTED. It locks the work for the duration of a batch. For a traversal it calls `refresh($key, $cursor)`. The returned cursor may contain arbitrary bytes, including an empty string. The work chooses whether to keep it even when the pass completes. Returning `more: true` puts a continuation at the back of the pending requests. A whole-work invalidation arriving during a pass waits for that pass to finish.

For tagged requests the worker takes a bounded batch, deduplicates tags and calls `refreshTags($key, $tags)`. This leaves the traversal cursor intact. The oldest eligible request chooses the next batch kind. A traversal and targeted corrections can take turns. Each batch commits its materialized output, consumption of the selected request IDs, cursor and next wake together. The [daily counter fixture](../../src/CacheRefresh/Tests/DailyCounts.php) shows both operations for a counter per user and day.

Before checking remaining requests, the worker deletes its wake. This waits for producers sharing it. A fresh statement sees their commits. Producers arriving during retirement claim another wake. Redelivery of an already retired ID is harmless.

A handler exception rolls the batch back to a savepoint. Failed requests retain their diagnostic, failure count and retry deadline. The cache schedules a delayed wake, with exponential delays from one second to a cap of 256 seconds. Failed inputs retry individually. Other eligible scopes can proceed, and fresh invalidations of a failed scope observe its delay. Queue delivery or infrastructure failures follow the queue's retry and dead-letter policy. Replay a quarantined delivery after restoring service.

See the [PostgreSQL guarantee suite](../../src/CacheRefresh/Tests/PostgresCacheRefreshTest.php) for the transaction, concurrency and recovery cases.
