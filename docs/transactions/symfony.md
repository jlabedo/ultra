# Unit-of-work Symfony integration

[UnitOfWorkExtension](../../src/UnitOfWork/Runtime/UnitOfWorkExtension.php)
registers a shared `UnitOfWork`. Bind `TransactionManager` to the connection used
by all participating database resources. Without a binding the extension falls back
to `NoTransactionManager`.

## Optional participants

EventStore integration is optional. When its package is installed and an `EventStore` service is declared,
the extension decorates it with `EventStoreUnitOfWork` and includes it in the unit of work.
Symfony resolves this optional decoration during compilation, so the service can be declared as a definition
or alias before or after the extension is built. Without that service, the decorator is removed and other
unit-of-work participants still flush and clear normally.

When the queue is configured, the extension buffers sends and acknowledgements and wraps
each delivery in the application unit of work. See [async delivery](../message-handling/async.md).

When MessageHandlingExtension is installed, the unit of work's around advice wraps compiled handlers. A read-only handler opens no transaction unless it requests one or participants report pending work. See [nested failure handling](README.md#unitofwork).

## Projection connection

The unit of work and projections resolve the same `Ultra\Transaction\TransactionManager`
service. Configuring `ultra.projection.postgres` obtains that manager from the
[PostgreSQL session](../postgres/session.md#choose-a-connection) selected by
`ultra.projection.postgres.connection` (default `Ultra\Postgres\Session`).
The projection implementation creates the cache with this connection and the shared
`UnitOfWork`. Use this same session for the journal and materialized writes. [Projection batches](../projections/README.md#projection-persistence)
use the same unit of work within the worker’s transaction.

For a runnable application using PostgreSQL event sourcing and a Mapped Table projection,
see the [Symfony event sourcing example](../../examples/symfony-event-sourcing/README.md).
It illustrates command work boundaries, separate projection batches and buffer cleanup after failures.

## Doctrine ORM

ORM participation is opt-in. With DoctrineBundle and `doctrine/orm` installed, register the adapter
as an autoconfigured service so UnitOfWorkExtension collects it as a participant.

```yaml
services:
    Ultra\UnitOfWork\DoctrineUnitOfWork:
        autoconfigure: true
        arguments:
            $registry: '@doctrine'
            $managerName: null

    Ultra\Postgres\Session:
        class: Ultra\Postgres_Doctrine\Connection
        arguments: ['@doctrine.dbal.default_connection']

    Ultra\Transaction\TransactionManager:
        factory: ['@Ultra\Postgres\Session', 'transactions']
```

For a named ORM manager, set `$managerName` and select its matching DBAL connection. Use a normal
service tag with a priority when its flush must precede or follow other participants:

```yaml
tags:
    - { name: ultra_unit_of_work.unit_of_work, priority: 100 }
```

The adapter resolves the current manager through the registry on each flush and clear. It does
not reset the manager itself. The [ORM participation contract](README.md#doctrine-orm-participation)
defines transaction, cleanup, failure and manager-replacement responsibilities.
