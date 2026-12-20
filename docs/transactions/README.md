# Unit Of Work

One `UnitOfWork` coordinates ordered participants and a transaction manager. Reuse it for
sequential work. Concurrent operations need separate instances and buffers.

For application code, start with [run and nested failures](#unitofwork).
For immediate SQL or locks, check [transaction ownership](#recommended-ownership).
For a custom participant, implement the lifecycle below and choose a [priority](#priority).

## Core Contract

[UnitOfWorkParticipant](../../src/UnitOfWork/Runtime/UnitOfWorkParticipant.php)
leaves transaction management to the caller.

- `hasPendingChanges()` returns true only when flushing would perform transactional work.
- `flush()` assumes the caller has already opened the surrounding transaction, if one is needed.
- A successful `flush()` consumes completed buffered operations, including checked expectations. Without new
  changes, another flush performs no new writes and does not repeat completed checks. New changes can be
  buffered and flushed without calling `clear()` between flushes.
- Flushing does not commit the surrounding transaction. A later rollback still undoes its writes, but does
  not restore consumed buffers. On flush or commit failure, roll back and clear before starting fresh work.
- `clear()` abandons pending work and clears in-memory tracking, without rolling back executed writes.
  The unit of work calls it at the end of the work scope. An enclosing application transaction can
  still be active at that point.

## Transaction Manager

The PHP-only [`ultra/transaction`](../../src/UnitOfWork/Transaction/composer.json) package
defines [`Ultra\Transaction\TransactionManager`](../../src/UnitOfWork/Transaction/TransactionManager.php)
for both the unit-of-work flush and projections. Configure one manager for resources that
participate in the same transaction.

| Mode | With an active transaction | Without an active transaction |
| --- | --- | --- |
| `Own` (default transaction manager mode) | Reject the operation | Open and finalize a transaction |
| `JoinOrStart` (application unit-of-work flush) | Join the current transaction | Open and finalize a transaction |
| `JoinIfActive` (append without projection work) | Join the current transaction | Run the callback directly |

An owned transaction commits on success and rolls back on failure. A failure in joined
work marks the enclosing transaction rollback-only even when the caller catches the
exception. Callbacks leave finalization to the transaction owner. The manager exposes
`isTransactionActive()` so decorators can determine whether they can observe finalization.
`Ultra\Transaction\NoTransactionManager` runs callbacks directly and always reports an inactive transaction.

For [PostgreSQL](../postgres/session.md#choose-a-connection), obtain the manager from
`$db->transactions()`. The connection coordinates transaction commands with pending pipeline
work and applies [SQL error mapping](../postgres/session.md#sql-errors). The unit of work only needs
`Ultra\Transaction\TransactionManager`. Inject the database connection directly into repositories.

For an existing Doctrine session, install `ultra/postgres-doctrine`. An optional isolation override
applies to transactions the adapter owns.

```php
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Postgres_Doctrine\Connection;

$db = new Connection($doctrine, isolationLevel: TransactionIsolationLevel::READ_COMMITTED);
$transactions = $db->transactions();
```

Without an explicit isolation level, the connection's configuration is used. When the
adapter owns a transaction and has an isolation override, it temporarily sets it through DBAL
and restores the previous level after commit or rollback. Joined work uses the active
transaction's isolation. Configure isolation through DBAL so its cached connection
configuration remains consistent with the database session.

Applications working directly with Doctrine can construct
[`Ultra\Postgres_Doctrine\TransactionManager`](../../src/Postgres/Doctrine/TransactionManager.php)
with the Doctrine connection. This standalone manager preserves Doctrine exceptions by default
and operates outside the session's pipeline coordination.

When migrating from `Ultra\Transaction\DbalTransactionManager`, use the manager from the shared
PostgreSQL session where available. Replace `DbalUnitOfWork` with `UnitOfWork` and inject
the connection separately where code previously called `$unitOfWork->connection()`.

### Shared in-memory storage

[`ultra/in-memory-storage`](../../src/UnitOfWork/InMemory/composer.json) provides a
process-local store and a transaction manager independent of Symfony or PHPUnit. Pass one
`InMemoryStorage` to the in-memory adapters that should share state and to their transaction
manager.

Install `ultra/in-memory-storage` when using in-memory adapters from individual runtime
packages. `ultra/ultra` already includes it, and `ultra/testing-in-memory` requires it.

```php
$storage = new InMemoryStorage();
$events = new InMemoryEventStore(storage: $storage);
$queue = new InMemoryQueue(storage: $storage);
$transactions = new InMemoryTransactionManager($storage);
```

The manager restores the backing arrays together on rollback, including arrays first used
during the failed transaction. Keep immutable values in those arrays or register a snapshot
for mutable application objects. Pass an existing manager as the second constructor argument
to coordinate with its transaction. The memory snapshots are kept until that manager
finishes its commit or rollback. Open the enclosing scope through the shared-memory manager
so it can observe finalization.

For Symfony test lifecycle and clocks, see [in-memory test sessions](../testing/in-memory.md).

## UnitOfWork

```php
use Ultra\UnitOfWork\UnitOfWork;

$unitOfWork = new UnitOfWork(
    [$eventStoreUnitOfWork, $mappedTableUnitOfWork],
    $db->transactions(),
);

$unitOfWork->run(function () use ($mediator, $context): void {
    $mediator->send(new A(), $context);
    $mediator->send(new B(), $context);
});
```

The outermost `run()` flushes pending changes on success and calls `clear()` after success
or failure. Nested calls share this scope, including compiled message handlers. A nested
exception marks it rollback-only even if caught. An explicit `markRollbackOnly()` has the
same effect. Earlier writes in an owned transaction are rolled back and remaining buffers
are discarded. Start each independent operation with clean buffers.

### Recommended ownership

By default, the transaction starts at the first flush. A clean run needs no transaction.
[PostgreSQL pipelines](../postgres/session.md#transactions-inside-a-pipeline) are implicit.
Give `UnitOfWork` the manager returned by the same `$db->transactions()` so pending reads finish
before the transaction starts and deferred validations finish before commit. If no transaction
starts, the application must await or [synchronize](../postgres/session.md#synchronization) any
remaining database work before reporting success.

Call `ensureTransaction()` inside `run()` before taking locks or making immediate writes.
Use the same connection for every database participant. `isActive()` reports a work scope, which
may still be transaction-free. Use `isTransactionActive()` to check the transaction itself.
With the [standalone PostgreSQL driver](../postgres/session.md#explicit-transaction), this
includes the interval between sending `BEGIN` and receiving its confirmation.
An intermediate `flush()` keeps the transaction open.

The unit commits only a transaction it started. If the application already has a transaction,
it retains ownership. A failed run marks that transaction rollback-only. For one commit
across several runs, use the same manager around them.

```php
$transactions->transactional(function () use ($unitOfWork, $first, $second): void {
    $unitOfWork->run($first);
    $unitOfWork->run($second);
});
```

Workers using their own transaction or savepoint call `runInTransaction()`. It flushes and
clears, leaving rollback and commit to the caller. A rollback-only outcome throws so the
worker can undo its batch. During a flush, synchronous projections use the same
participants without starting another scope.

## Doctrine ORM participation

[`DoctrineUnitOfWork`](../../src/UnitOfWork/Runtime/DoctrineUnitOfWork.php) adapts Doctrine's current object manager
to the existing unit-of-work contract. The adapter depends only on `doctrine/persistence` and its
`ManagerRegistry`/`ObjectManager` interfaces. For ORM participation, install `doctrine/orm` and supply
its registry:

```php
$orm = new DoctrineUnitOfWork($registry, managerName: null);
$unitOfWork = new UnitOfWork([$eventStoreUnitOfWork, $orm], $db->transactions());
```

The optional name selects a manager; `null` selects the registry's default manager. The selected ORM
manager must use the exact DBAL connection managed by the transaction manager. Participant order
determines when its flush runs relative to other participants.

- `hasPendingChanges()` always returns `true`: ORM dirty checking happens during flush, including
  modifications to already managed entities. Enrolling ORM therefore requests a flush transaction
  even when the application work made no changes.
- `flush()` resolves the current manager through the registry and calls its `flush()` inside the
  transaction shared with the other participants. The transaction owner controls the final commit.
- `clear()` resolves the current manager and calls its `clear()` after success or failure. Managed
  entities become detached, including entities returned from the outermost work callback.

Ultra neither closes nor resets the manager, including when another participant fails after the ORM
flush. If Doctrine closes its manager on an ORM flush failure, the application remains responsible
for replacing it before another run. The adapter follows registry replacements between runs and
never caches the manager. Do not replace the selected manager during an active run.

Prepare ORM changes inside the work callback and start runs with clean participant state. Cleanup
does not restore PHP objects to their previous values; retry decisions with freshly loaded data.
See [Symfony wiring](symfony.md#doctrine-orm) for explicit service registration.

## Ordering and limits

Without an earlier transaction request, reads and decisions precede the flush transaction.
`UnitOfWork` follows caller-provided participant order.
StateStore orders declared query guards and manual guards.
Ordering reduces deadlock risks but does not eliminate conflicts with other writers or locks
acquired in a different order. Read [query guards](../stored-state/query-guards.md) when changing
those protocols and the [ADR](../adr/0003-defer-transactions-to-ordered-flush.md) for rationale.

## Priority

Symfony collects participants by descending tag priority. The event store runs at **10**,
Mapped Table at **0**, queue acknowledgements at **-90** and enqueues at **-100**.
When one participant produces work for another, give the producer the higher priority.
Manually assembled units use the order supplied to the constructor.

The Symfony projection integration reserves the lowest priority for the
[refresh participant](../cache-refresh/README.md#refresh-after-source-writes).
The unit visits each participant once in order. A synchronous calculation can
produce new writes, so the refresh participant flushes newly pending work
in the same order before processing dependent tags.

Use Symfony's `AsTaggedItem` attribute to tune flush order:

```php
#[AsTaggedItem(priority: -100)]
final class TransactionalOutboxSender implements UnitOfWorkParticipant {}
```

## Low-Level Usage

Outside `run()`, buffer operations and call `$unitOfWork->flush()` to join an active transaction
or start and finalize one. The caller owns cleanup in this case. Use `clear()` in a `finally`
block at the end of the operation. Calling a participant directly requires the caller to
supply its transaction too.

For service registration, read [Symfony wiring](symfony.md).

## Guarantee suites

The context's runtime and container guarantees live together under `src/UnitOfWork/Tests`.

| Guarantee | Suite and useful variants |
| --- | --- |
| Components retain caller order for flush and clear; pending work is aggregated; work finishes before the flush transaction and always clears | [FlushCoordinationTest](../../src/UnitOfWork/Tests/FlushCoordinationTest.php): keyed arrays, generators with repeated keys, empty/clean/dirty components, success, work failure and flush failure |
| The transaction manager controls ownership, rollback-only handling, and isolation | [TransactionOwnershipTest](../../src/UnitOfWork/Tests/TransactionOwnershipTest.php): owned, joined and transaction-free work, callback results and failures, and explicit isolation overrides |
| The memory transaction manager restores existing and lazily created data together | [InMemoryStorageTest](../../src/UnitOfWork/Tests/InMemoryStorageTest.php): rollback and retry without a container or external transaction manager |
| Nested work shares the outer boundary; caught failures or explicit rollback-only prevent flushing; later runs start clean | [NestedWorkTest](../../src/UnitOfWork/Tests/NestedWorkTest.php): success, propagated/caught failures, active and idle rollback-only requests, unit of work reuse |
| Compiled handlers and hooks share one work boundary and retain caller context | [HandlerWorkBoundaryTest](../../src/UnitOfWork/Tests/HandlerWorkBoundaryTest.php): commands, queries, synchronous events, asynchronous consumers, hook writes and handler/flush failures |
| Container assembly collects participants in priority order, optionally decorates the event store and supplies the unit of work and default transaction manager | [ContainerCompositionTest](../../src/UnitOfWork/Tests/ContainerCompositionTest.php): autoconfiguration, explicit tags, priority, absence of an event store, early/late definitions and aliases, flush and clear |
| ORM participates in the unit of work's transaction and cleanup, including when the application owns commit | [OrmParticipationTest](../../src/UnitOfWork/Tests/OrmParticipationTest.php): container enrollment, loaded-entity updates, nested work, application commit and rollback, rollback-only after flush failure, and default/named manager replacement |

[Local support](../../src/UnitOfWork/Tests/Support) shares call recording and container setup without moving assertions out of the suites. Compiled test artifacts use a separate directory per case; Postgres tables are temporary and scoped to each connection. Storage semantics remain owned by EventStore, MappedTable, StateStore and MessageHandling; these suites verify their coordination boundaries and assembly. Follow the shared [test-refactoring rules](../development.md#refactoring-tests) when changing this map.
