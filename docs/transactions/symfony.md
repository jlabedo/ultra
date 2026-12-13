# Unit-of-work Symfony integration

[UnitOfWorkExtension](../../src/UnitOfWork/Runtime/UnitOfWorkExtension.php) wires services directly from the UnitOfWork package.

The extension registers the shared UnitOfWork and its transaction manager. For unit of work behavior, nested failures and flush ordering, read the [transaction contract](README.md).

EventStore integration is optional. When its package is installed and an `EventStore` service is declared,
the extension decorates it with `EventStoreUnitOfWork` and includes it in the unit of work.
Symfony resolves this optional decoration during compilation, so the service can be declared as a definition
or alias before or after the extension is built. Without that service, the decorator is removed and other
unit-of-work participants still flush and clear normally.

When the queue is configured, the extension buffers sends and acknowledgements and wraps
each delivery in the application unit of work. See [async delivery](../message-handling/async.md).

When MessageHandlingExtension is installed, the unit of work's around advice wraps compiled handlers. A read-only handler opens no transaction unless it requests one or participants report pending work. The extension defaults to NoTransactionManager if no TransactionManager service exists. Configure a real transaction manager for the same connection as participating database resources.

The unit of work and projections resolve the same `Ultra\Transaction\TransactionManager`
service. Configuring `ultra.projection.postgres` supplies a DBAL transaction manager for
the configured projection connection. `DbalUnitOfWork` and `UnitOfWork` then resolve to the
same instance. The cache and its worker obtain the connection from that instance.
An application service definition or alias for the
contract takes precedence. [Projection batches](../projections/README.md#projection-persistence)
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

    Ultra\Transaction\DbalTransactionManager:
        arguments:
            $connection: '@doctrine.dbal.default_connection'

    Ultra\Transaction\TransactionManager:
        alias: Ultra\Transaction\DbalTransactionManager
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
