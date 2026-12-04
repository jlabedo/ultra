# Ultra\Coordination

Coordination provides independently usable primitives for tracking pending work,
coordinating workers and signaling work availability. Projections use these
primitives for activity tracking and scheduling. [Materialized query refresh](refresh.md)
uses them with a separate publication protocol for results derived from current state.

## Read-model maintenance

[`ReadModelCoordinator`](../../src/Coordination/Runtime/Maintenance/ReadModelCoordinator.php)
takes a map of model IDs to `ReadModelMaintenance` implementations. One pass gives each
model one turn in registration order. A turn accepts a positive step limit. By default,
a single model uses its own limit and a shared pass gives each model up to 100 steps.
A step can be a projection batch or a refresh publication. The budget applies at step
boundaries. Elapsed time depends on how long each step takes.

A turn reports `Progressed` when work advanced, `Idle` when no work was available,
or `Retry` when contention or incomplete discovery calls for another pass.
Execution errors propagate to the caller, which owns polling and wake-up policy.
Each implementation discovers its units of work and owns its transaction, progress
and publication requirements. The model ID identifies the registered maintenance
implementation, which determines its dirty keys and concurrency scopes.

The [compliance application](../../examples/compliance/README.md#exécuter-les-traitements-en-arrière-plan)
registers both its source projection and its materialized eligibility query. The
projection writes the downstream invalidations in its source transaction. This lets
both models run with their own progress and protection against stale writes.

### DependencyInjection integration

`ultra/coordination` includes the extension for compiling the maintenance registry.
It uses `ultra/container`, which brings in Symfony DependencyInjection and is already
installed with UltraBundle. The Coordination runtime can be used without Symfony.
Register an autoconfigured
[`RefreshHandler`](../../src/Coordination/Runtime/Refresh/RefreshHandler.php) with
[`#[MaterializedView('order_totals')]`](../../src/Coordination/Runtime/Attribute/MaterializedView.php).
The handler prepares a `RefreshStep` for the supplied `PendingKey`. Coordination
discovers channels, schedules refresh and handles publication. See
[EligibilityRefresh](../../examples/compliance/src/Refresh/EligibilityRefresh.php).

A view uses the `RefreshWorker` service by default. When declaring several views,
name a worker service for each with `worker: 'app.order_totals_worker'` and give
each worker its own dirty-key tracker. Producers use that same tracker to mark dirty scopes.

[`CoordinationExtension`](../../src/Coordination/Runtime/Symfony/CoordinationExtension.php)
works with a plain `ContainerBuilder`. `UltraBundle` discovers it in Symfony applications
that use the default extension list. When assembling the container directly, install
`ultra/container` and call `(new CoordinationExtension())->build($container)` before
compilation. Inject `ReadModelCoordinator` into the application's worker. Symfony
Console is optional.
`ProjectionExtension` contributes the projection group when `#[Projection]` services
are registered. Integrations that supply their own scheduling strategy can register a
`ReadModelMaintenance` with the `ultra.read_model_maintenance` tag, a model `id` and
an optional integer `priority`. Higher priority entries run first.

### Symfony worker

With Symfony Console installed, Coordination registers the shared worker command.

```bash
php bin/console ultra:read-model:run
php bin/console ultra:read-model:run --once --max-steps=10
```

The command runs one pass per iteration and polls again after a pause when nothing
advanced. `--once` executes one pass and exits. Use `-v` for model statuses and
`--worker-id` to supply a worker identifier. `--max-steps` sets the limit per model.
Each shared pass gives the projection group a turn before the materialized views.
With projections only, the default uses the native coordinator's cycle and batch
settings. The projection group uses the native global poll and assignment plan.

The application owns the query and the mapping from source changes to dirty keys.
Configure the [refresh publication and tracker](refresh.md) on the same connection
as the result writes, and record invalidations in the source write transaction.

### Queue wake-up

With `ultra/message-handling`, `ultra/message-handling-compiler` and a configured
queue, the compiled registry accepts `WakeReadModelCoordinator`. The queue worker
gives all registered maintenance implementations one turn, with the same limits
and order as `ultra:read-model:run --once`. Polling picks up work left after that
pass, including work delayed by contention or a step limit.

The default projection activator sends this wake after reserving the existing
debounce window. Producers that update a materialized view directly can
[signal a wake after recording invalidations](refresh.md#declare-and-record-effects).

## Primitives

### `Tracking\DirtyKeyTracker`

A coalesced, lost-update-safe ledger of pending work. Producers record coarse
markers as `(channel, key)` pairs; a per-pair counter absorbs repeats. A consumer
reads the pending keys, processes them against current state, then `drainSeen()`s
exactly the counters it observed.

- `channel` is the coarse partition that selects *how* work is processed; `key`
  is the fine-grained dirty unit within it.
- `bumpMany()` increments the counter once per distinct `(channel, key)` pair in the batch.
  PostgreSQL records a non-empty batch in one statement.
- The counter is the basis of the lost-update-safe drain: `drainSeen()` subtracts
  only the observed value, so markers bumped concurrently during processing
  survive to the next cycle. Re-processing a key is therefore harmless.
- `drainSeen()` returns the number of keys whose positive live counter was
  reduced by a positive observed counter. Missing keys, already drained keys
  and non-positive observations do not count; repeating an observation after
  its counter reaches zero returns `0` in both implementations.
- Row count is bounded by the number of *distinct dirty keys*, not by event
  volume.

```php
$tracker->bump('orders', $orderId);          // producer
foreach ($tracker->pendingForChannel('orders') as $k) { /* recompute */ }
$tracker->drainSeen('orders', [$orderId => $seenCounter]);
```

Implementations: `InMemory\InMemoryDirtyKeyTracker`,
`Ultra\Coordination_Postgres\Tracking\PostgresDirtyKeyTracker`.

### `Lease\CoordinatorLease`

A singleton-worker lease with a debounced wake signal. At most one worker holds
the lease for a given coordinator key; the lease expires unless renewed, so a
dead holder is eventually superseded. `markWakeEnqueued()` returns true at most
once per TTL window (and never while a coordinator is already live), so many
"work arrived" notifications collapse into a single wake.

The coordinator key lets independent subsystems each run their own singleton.

Implementations: `InMemory\InMemoryCoordinatorLease`,
`Ultra\Coordination_Postgres\Lease\PostgresCoordinatorLease`.

PostgreSQL uses a single conditional upsert for each `acquire()` and
`markWakeEnqueued()` call. It resolves concurrent attempts against the current
row, including the first reservation for a key. Acquiring the row clears any
pending wake. Both methods sample the clock before sending the statement, so
time spent waiting on the row counts toward the lease duration or wake TTL.
`acquire()` returns false if the lease has already expired when the statement
returns. In a caller-owned transaction, the upsert's row lock can survive a
refused attempt until the transaction ends.

### `Lease\Activator`

The minimal "work is available" signal. How a worker is actually woken (enqueue a
message, ping a loop, no-op in tests) is the implementation's concern; subsystems
that must target a specific worker extend this with their own methods.

## Non-goals

This is **not an outbox**. The dirty-key tracker carries no ordering and no
payload — only "this key is dirty." If you need ordered or payloaded delivery,
use a different primitive; do not grow one onto this.

## Wiring note

A framework bundle that consumes these should register its tracker and lease
under **its own private service ids**, not under the `DirtyKeyTracker` /
`CoordinatorLease` interface ids. Binding the interface id globally would clash
with any application that wires its own coordination services for an unrelated
job. (The projection runtime follows this: see
`ProjectionExtension::DIRTY_KEY_TRACKER_ID` / `COORDINATOR_LEASE_ID`.)

## PostgreSQL migrations

For standalone coordination, declare the tables managed by
[`bin/console ultra:schema:generate`](../schema/README.md#from-symfony) in `UltraBundle`:

```yaml
ultra:
    coordination:
        postgres:
            dirty_keys: coordination_dirty_keys
            leases: coordination_leases
            refresh_revisions: coordination_refresh_revisions
```

Each entry is optional. Use the same unqualified table names when constructing the adapters.
The [projection configuration](../projections/README.md#storage-and-deployment) already includes its
own tracker and lease tables.

## Guarantee suites

Runtime and Postgres guarantees live together under
[`src/Coordination/Tests`](../../src/Coordination/Tests). Common scenarios run
against both implementations through a backend provider; setup and cleanup stay
in the context's support fixture, with assertions in the suites.

| Guarantee | Suite |
| --- | --- |
| Coalesced observations, busiest keys, limits, channel isolation, lost-update-safe acknowledgements and reduced-key counts | [PendingWorkTest](../../src/Coordination/Tests/PendingWorkTest.php) |
| Optimistic refresh publication, overlapping workers, surviving invalidations and rollback | [RefreshPublicationTest](../../src/Coordination/Tests/RefreshPublicationTest.php) |
| One budgeted turn per read model and a result for each turn | [ReadModelCoordinatorTest](../../src/Coordination/Tests/ReadModelCoordinatorTest.php) |
| Exclusive ownership, holder-only release and renewal, independent keys and expiration | [LeaseOwnershipTest](../../src/Coordination/Tests/LeaseOwnershipTest.php) |
| Wake debounce, live-holder suppression, expiry and recorded work signals | [WakeSignalsTest](../../src/Coordination/Tests/WakeSignalsTest.php) |
| Postgres contention on absent and existing keys, exclusive lease and wake reservations, live-holder suppression, transaction visibility and rollback | [LeasePersistenceTest](../../src/Coordination/Tests/LeasePersistenceTest.php) |

The persistence suite's contention cases use a separate worker process and
connection, and belong to the `slow` group. They observe the competing request
waiting on a database lock before allowing the first transaction to commit.
Projection keeps its own composition scenarios for bucket activity, scheduling
and worker activation. General audit and deletion rules are in
[Refactoring tests](../development.md#refactoring-tests).
