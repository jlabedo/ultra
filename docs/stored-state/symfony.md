# State Store Bundle

`StateStoreExtension` wires the state store into Symfony's dependency injection container. The default
`Ultra\SymfonyBundle\UltraBundle` includes this extension, `SchemaExtension` and `MappedTableExtension` when installed.
In a custom container, build all three extensions before compilation, alongside the mapper and unit-of-work extensions.

## Services and state discovery

Register the [static schema fragments](mapped-table.md#compile-row-sets-from-schema)
and `#[Ultra\StateStore\Attribute\State]` classes as autoconfigured resources. Register repositories as
autowired services. The compiler binds roots and collection items by [Schema table ID](mapping.md#mapping).
StateStore and services injecting the row set by definition share the same instance. The composite unit of
work enrolls a single `MappedTableUnitOfWork` for these row sets.

### Diagnose a binding failure

Compilation verifies the complete key and exposed column names. It also checks PHP representations declared by codecs and nullability when the mapping provides that information.
A state may map a subset of the non-key columns. An item table needs its complete owner and item key
and a declared owner dependency matching the parent state and column mapping. Declare collection items in
the property's Mapper type, for example `list<OrderLineState>`.

## Adapter and transaction connection

The application provides `MappedTableAdapter` and a configured mapper. The adapter handles query guard
locks and row sets on the same connection. For PostgreSQL with DoctrineBundle, use the
[Doctrine adapter](../dbal/README.md#choose-a-connection) and share the Doctrine service.

```yaml
services:
    _defaults:
        autowire: true
        autoconfigure: true

    App\:
        resource: '../src/'

    Ultra\Dbal\Connection:
        class: Ultra\Dbal_Doctrine\Connection
        arguments: ['@doctrine.dbal.default_connection']

    Ultra\MappedTable\MappedTableAdapter:
        class: Ultra\MappedTable\PostgresMappedTableAdapter
        arguments: ['@Ultra\Dbal\Connection']
```

For native pipelining with Doctrine, configure the [Ultra PostgreSQL driver](../postgres/README.md#doctrine-dbal)
and replace the `Ultra\Dbal\Connection` definition above with these services.

```yaml
    Ultra\Postgres_DBAL\Pipeline:
        arguments: ['@doctrine.dbal.default_connection']

    Ultra\Dbal\Connection:
        class: Ultra\Dbal_Postgres\Connection
        factory: ['@Ultra\Postgres_DBAL\Pipeline', 'connection']
        arguments: [64]
```

The transaction manager used by `UnitOfWork`, the shared mapped table adapter and query
callbacks must all use the same connection. For an in-memory unit of work, use the adapter's `InMemoryRowDatabase`
as the `TransactionManager`.

See the [state mapping contract](mapping.md) for mappings and the [coworking service
configuration](../../examples/coworking/config/services.yaml) for a complete application example.

## Query guard declarations

Register [MappedTable query guards](query-guards.md) against the shared row set definitions. The same guard
participates in direct writes and writes prepared by StateStore.
