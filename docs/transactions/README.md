# Unit Of Work

Minimal unit-of-work contract for buffering operations and flushing them later inside an external transaction boundary.

## Core Contract

```php
interface UnitOfWork
{
    public function hasPendingChanges(): bool;

    public function flush(): void;

    public function clear(): void;
}
```

`UnitOfWork` implementations do not open transactions themselves.

- `hasPendingChanges()` returns true only when flushing would perform transactional work.
- `flush()` assumes the caller has already opened the surrounding transaction, if one is needed.
- A successful `flush()` consumes completed buffered operations, including checked expectations. Without new
  changes, another flush performs no new writes and does not repeat completed checks. New changes can be
  buffered and flushed without calling `clear()` between flushes.
- Flushing does not commit the surrounding transaction. A later rollback still undoes its writes, but does
  not restore consumed buffers. On flush or commit failure, roll back and clear before starting fresh work.
- `clear()` abandons pending work and clears in-memory tracking, without rolling back executed writes.
  The runner calls it at the end of the work scope. An enclosing application transaction can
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
`NoTransactionManager` runs callbacks directly and always reports an inactive transaction.

`DbalTransactionManager` is the optional Doctrine DBAL adapter (requires `doctrine/dbal`):

```php
$transactions = new DbalTransactionManager(
    $connection,
    isolationLevel: TransactionIsolationLevel::READ_COMMITTED,
);
```

Without an explicit isolation level, the connection's configuration is used. When the
adapter owns a transaction and has an isolation override, it temporarily sets it through DBAL
and restores the previous level after commit or rollback. Joined work uses the active
transaction's isolation. Configure isolation through DBAL so its cached connection
configuration remains consistent with the database session.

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

## UnitOfWorkRunner

`UnitOfWorkRunner` is the user-facing API for application work that should flush on success and clear afterward:

```php
$runner->run(function () use ($mediator, $context): void {
    $mediator->send(new A(), $context);
    $mediator->send(new B(), $context);
});
```

`TransactionalUnitOfWorkRunner` runs the callback first. If the unit of work has pending changes, it then flushes through `TransactionManager` and clears the unit of work after success or failure. If no changes are pending, it skips the transaction and only clears buffered state.

Workers that already manage their transaction can call `runInTransaction()`. The runner flushes
inside the caller’s transaction and clears the participants at the end of the scope. It rejects
an overlapping scope and raises an exception if the work was marked rollback-only, so the caller
can roll back instead of committing progress.

Nested calls to `run()` join the active runner. A nested exception marks the active run rollback-only before rethrowing; if outer code catches that exception, the outer runner clears the unit of work instead of flushing.

### Recommended ownership

The outermost runner call defines which buffered changes must succeed or be abandoned together.
With MessageHandling integration, this scope is established automatically around compiled handlers,
including ordinary handlers and queries, not only decision handlers. Nested handlers using the same
runner join the current scope. Wrap several message dispatches in an explicit `run()` to group them;
successive top-level dispatches otherwise flush and clear independently.

The runner flushes with `JoinOrStart`. When it opens a SQL transaction, it does so after the
work callback and finalizes it before returning. When the application opens a transaction
first, the flush joins it. A successful `run()` leaves commit to the application, so errors
at commit can surface after it returns. A failed flush marks the joined transaction rollback-only
even if the caller catches the exception. All participants must use the transaction's connection.

To give several runs one commit, open the transaction through the same configured manager:

```php
$transactions->transactional(function () use ($runner, $first, $second): void {
    $runner->run($first);
    $runner->run($second);
});
```

The runner clears participants at the end of the outermost scope, including when preparation fails
or nested work marks the scope rollback-only. A fresh scope must not reuse abandoned changes.

## Doctrine ORM participation

[`DoctrineUnitOfWork`](../../src/UnitOfWork/Runtime/DoctrineUnitOfWork.php) adapts Doctrine's current object manager
to the existing unit-of-work contract. The adapter depends only on `doctrine/persistence` and its
`ManagerRegistry`/`ObjectManager` interfaces. For ORM participation, install `doctrine/orm` and supply
its registry:

```php
$orm = new DoctrineUnitOfWork($registry, managerName: null);
$unitOfWork = new CompositeUnitOfWork([$orm, $eventStoreUnitOfWork]);
$runner = new TransactionalUnitOfWorkRunner($unitOfWork, new DbalTransactionManager($connection));
```

The optional name selects a manager; `null` selects the registry's default manager. The selected ORM
manager must use the exact DBAL connection managed by the transaction manager. Composite ordering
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

In a standalone run, reads and decisions precede the flush transaction. An application transaction
opened before the run also encloses its reads and decisions. CompositeUnitOfWork follows
caller-provided component order. StateStore orders declared query guards and manual guards.
Ordering reduces deadlock risks but does not eliminate conflicts with other writers or locks
acquired in a different order. Read [query guards](../stored-state/query-guards.md) when changing
those protocols and the [ADR](../adr/0003-defer-transactions-to-ordered-flush.md) for rationale.

## CompositeUnitOfWork

`CompositeUnitOfWork` lets you compose several unit-of-work instances and flush them in a deterministic caller-defined order.

```php
$unitOfWork = new CompositeUnitOfWork([
    $eventStoreUnitOfWork,
    $mappedTableUnitOfWork,
]);
```

## Priority

When using the Symfony bundle, autoconfigured unit-of-work services are collected with Symfony's tagged-iterator support. Use Symfony's `AsTaggedItem` attribute to tune flush order:

```php
#[AsTaggedItem(priority: -100)]
final class TransactionalOutboxSender implements UnitOfWork {}
```

## Low-Level Usage

```php
$handler($message);

$connection->beginTransaction();

try {
    $unitOfWork->flush();

    $connection->commit();
} catch (\Throwable $exception) {
    if ($connection->isTransactionActive()) {
        $connection->rollBack();
    }

    throw $exception;
} finally {
    $unitOfWork->clear();
}
```

The package stays intentionally small so concrete packages can implement their own buffering, locking, and validation strategies without forcing a bigger shared protocol.

For service registration, read [Symfony wiring](symfony.md).

## Guarantee suites

The context's runtime and container guarantees live together under `src/UnitOfWork/Tests`.

| Guarantee | Suite and useful variants |
| --- | --- |
| Components retain caller order for flush and clear; pending work is aggregated; work finishes before the flush transaction and always clears | [FlushCoordinationTest](../../src/UnitOfWork/Tests/FlushCoordinationTest.php): keyed arrays, generators with repeated keys, empty/clean/dirty components, success, work failure and flush failure |
| The transaction manager controls ownership, rollback-only handling, and isolation | [TransactionOwnershipTest](../../src/UnitOfWork/Tests/TransactionOwnershipTest.php): owned, joined and transaction-free work, callback results and failures, and explicit isolation overrides |
| The memory transaction manager restores existing and lazily created data together | [InMemoryStorageTest](../../src/UnitOfWork/Tests/InMemoryStorageTest.php): rollback and retry without a container or external transaction manager |
| Nested work shares the outer boundary; caught failures or explicit rollback-only prevent flushing; later runs start clean | [NestedWorkTest](../../src/UnitOfWork/Tests/NestedWorkTest.php): success, propagated/caught failures, active and idle rollback-only requests, runner reuse |
| Compiled handlers and hooks share one work boundary and retain caller context | [HandlerWorkBoundaryTest](../../src/UnitOfWork/Tests/HandlerWorkBoundaryTest.php): commands, queries, synchronous events, asynchronous consumers, hook writes and handler/flush failures |
| Container assembly collects participants in priority order, optionally decorates the event store and supplies the runner and default transaction manager | [ContainerCompositionTest](../../src/UnitOfWork/Tests/ContainerCompositionTest.php): autoconfiguration, explicit tags, priority, absence of an event store, early/late definitions and aliases, flush and clear |
| ORM participates in the runner's transaction and cleanup, including when the application owns commit | [OrmParticipationTest](../../src/UnitOfWork/Tests/OrmParticipationTest.php): container enrollment, loaded-entity updates, nested work, application commit and rollback, rollback-only after flush failure, and default/named manager replacement |

[Local support](../../src/UnitOfWork/Tests/Support) shares call recording and container setup without moving assertions out of the suites. Compiled test artifacts use a separate directory per case; Postgres tables are temporary and scoped to each connection. Storage semantics remain owned by EventStore, MappedTable, StateStore and MessageHandling; these suites verify their coordination boundaries and assembly. Follow the shared [test-refactoring rules](../development.md#refactoring-tests) when changing this map.
