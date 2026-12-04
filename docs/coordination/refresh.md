# Refreshing materialized queries

`RefreshWorker` discovers pending work and publishes replacements for bounded parts
of a materialized result. The application owns the query, the marker keys and the
rows each key affects. A `RefreshHandler` prepares one replacement for the supplied
`PendingKey`. For an event-sourced example, see [compliance](../../examples/compliance/README.md).

## Declare and record effects

The producer identifies the affected keys and calls `DirtyKeyTracker::bump()` in the
source write transaction. A producer that moves data between scopes marks both the old and
new scopes. A coarse key can defer expanding a large cross-product until the refresh. SQL
and StateStore writers can participate by recording the same markers transactionally. The
worker does not derive dependencies from SQL or subscribe to source changes.

To [wake the queue worker](README.md#queue-wake-up), inject
[`MessageHandlingReadModelActivator`](../../src/Coordination/Runtime/MessageHandling/MessageHandlingReadModelActivator.php)
and call `signalWorkAvailable()` after recording invalidations. Use the same
transaction connection for the writes, dirty markers and
[durable enqueues](../message-handling/async.md#outbox-and-external-effects).
Invalidations produced by a projection during a shared pass are available to the
dependent view on its turn in that pass.

Use one publication channel for all keys whose results can overlap. Coarse and fine keys
can share a channel. Compliance uses one per account because its subject and qualification
refreshes overlap within an account. Channels whose results are independent can publish concurrently.

## Prepare and publish a step

`RefreshWorker::run()` reads the channel revision before observing a pending key. The
application prepares a `RefreshStep` using the observed key and counter and reads current
source state outside the publication transaction. Preparation must be read-only. The step
contains a write closure and a count of the observed invalidations it covers. An empty
result may still require deleting rows from the materialized result.

`PostgresRefreshPublication` owns a `READ COMMITTED` write transaction. It compares and
advances the revision before running the closure. This prevents another preparation based
on the old revision from publishing, even across processes. The closure and the worker's
`drainSeen()` run on the same connection and commit with the revision. A source write that
bumps a counter after observation can leave the published result briefly stale. Its increment
remains pending for the next pass. A failed write or acknowledgement rolls back publication.

A multi-step refresh can publish partial changes and progress with acknowledgement zero.
Use durable progress to resume after a restart. At completion, acknowledge only the
observed count covered by the whole scan. For example, retain the count from the first page
so changes arriving between pages remain pending. Progress and readiness written by the
application belong to the same transaction as the corresponding result rows.

`run()` executes a turn for a specified channel. It returns the number of committed
steps and the stop reason (`Idle`, `Conflict` or `StepLimit`). `runPending()` discovers
channels from the worker's tracker and gives them turns under a shared step budget.
The worker remembers its position across passes so a busy channel leaves an
opportunity for other channels on a later pass. A conflict on one channel does not
prevent a refresh on another. `MoreChannels` means the discovery window may have
left pending channels for another pass. The worker reads the publication revision
before fetching the key and counter for each candidate channel.

Use the [read-model coordinator](README.md#read-model-maintenance) to schedule refresh
alongside other work. The application decides when results are readable and whether
to fall back to the source query.

Declare the revision table in [UltraBundle's migration configuration](README.md#postgresql-migrations)
or use `PostgresRefreshPublicationSchema` to install it directly. The tracker, publication
adapter and result writes must share a database connection. Keep revisions while workers run,
and route all overlapping result writes through the same publication channel. Resetting
materialized rows or progress outside that protocol is an offline operation.

[`InMemoryRefreshPublication`](../../src/Coordination/Runtime/InMemory/InMemoryRefreshPublication.php)
supports single-process tests. It rejects stale revisions and advances the channel after a successful
callback. The callback owns any transaction around its application writes. The
[in-memory test session](../testing/in-memory.md#application-wiring) shares revisions across kernel reboots.
