# Documentation routing

Source code and documentation follow functional contexts. Use the task table to locate the context and select its contract; compiler and integration packages belong to the context they support.

## Task routing

| When working on | Read | Source context | Owning packages |
| --- | --- | --- | --- |
| Routing, advice, handlers or message context | [Message handling](message-handling/README.md) | [MessageHandling](../src/MessageHandling) | MessageHandling, MessageHandling_Compiler |
| Decision effects including Send, state injection, or derived IDs | [Stateful contracts](message-handling/stateful.md), then [bindings and examples](message-handling/decisions.md) | [MessageHandling](../src/MessageHandling) | StatefulMessageHandling |
| Testing a decision's returned effects or violations in isolation | [Isolated decision tests](message-handling/decisions.md#test-a-decision-in-isolation) | [MessageHandling](../src/MessageHandling) | StatefulMessageHandling |
| Testing decisions through the compiled buses, stores and worker | [Decision integration tests](message-handling/decision-scenarios.md) | [MessageHandling](../src/MessageHandling) | StatefulMessageHandling |
| Modeling a saga that remembers progress across events | [Sagas](message-handling/sagas.md) | [MessageHandling](../src/MessageHandling), [StoredState](../src/StoredState) | MessageHandling, StatefulMessageHandling, StateStore |
| Stable message types and `MessageTypeMap` | [Persistent message types](message-handling/async.md#persistent-message-types) | [MessageHandling](../src/MessageHandling) | Messages, MessageHandling_Compiler, MessageHandling_PostgresQueue |
| Async dispatch, queue delivery, outbox or deployment compatibility | [Async delivery](message-handling/async.md) | [MessageHandling](../src/MessageHandling) | MessageHandling, MessageHandling_PostgresQueue |
| Event queries, checkpoints, append conditions or state replay | [Event sourcing](event-sourcing/README.md) | [EventSourcing](../src/EventSourcing) | Events, EventStore, EventStore_Postgres, EventSourcedState, EventSourcedState_Compiler |
| Personal data, PII, typed references, category erasure or reading personal fields in SQL | [Personal data](personal-data/README.md), [value objects](personal-data/README.md#map-value-objects), [decision effects](personal-data/README.md#return-personal-data-effects), [indexed search](personal-data/README.md#search-a-postgresql-projection), [joins and aggregates](personal-data/README.md#join-personal-fields-in-postgresql), [projection copies](personal-data/README.md#copies-and-projections) | [PersonalData](../src/PersonalData) | ultra/personal-data, ultra/personal-data-postgres |
| Comparing Ultra’s event store with Marten or exploring related features | [Marten comparison — research, not a contract](research/marten-ultra-event-store.md) | [EventSourcing](../src/EventSourcing), [Projection](../src/Projection) | EventStore, EventStore_Postgres, EventSourcedState, Projection |
| Row buffering, row-set reconciliation, mapped keys or storage adapters | [Mapped Table](stored-state/mapped-table.md) | [StoredState](../src/StoredState) | MappedTable |
| Preparing a MappedTable rewrite or reproducing its performance reference | [Rewrite preparation — research, not a contract](research/mapped-table-rewrite-reference.md) | [StoredState](../src/StoredState) | MappedTable |
| Inspecting a row-set plan and its executed PostgreSQL queries | [SQL inspection](stored-state/mapped-table.md#sql-inspection), then [standalone scenarios](../examples/mapped-table-sql/README.md) | [StoredState](../src/StoredState), [Testing](../src/Testing) | MappedTable, ultra/testing-postgres |
| State mapping, collections or optimistic row expectations | [Stored-state contracts](stored-state/README.md), then [mapping](stored-state/mapping.md) | [StoredState](../src/StoredState) | StateStore, StateStore_Bundle, MappedTable |
| Set-based invariants, query observations or cooperative locking | [Query guards](stored-state/query-guards.md) | [StoredState](../src/StoredState) | MappedTable |
| Manual SQL expectations or explicit guards | [Manual queries](stored-state/manual-queries.md) | [StoredState](../src/StoredState) | StateStore |
| Designing cache families and projection refresh | [Architecture](adr/0006-cache-families.md), then [execution diagrams and examples](research/cache-refresh-projections.md) | [Projection](../src/Projection), [CacheRefresh](../src/CacheRefresh) | Projection, CacheRefresh |
| Register or consume an asynchronous PostgreSQL projection | [PostgreSQL asynchronous projections](projections/README.md#postgresql-asynchronous-projections) | [Projection](../src/Projection), [CacheRefresh](../src/CacheRefresh) | Projection_Postgres, CacheRefresh_Postgres |
| Projection handlers, ordering, checkpoints or replay | [Projections](projections/README.md) | [Projection](../src/Projection) | Projection, Projection_Postgres |
| Controller DTOs without Serializer, MapQueryString or MapRequestPayload | [Mapper value resolver](mapping/README.md#controller-arguments-without-symfony-serializer) | [Mapper](../src/Mapper) | Mapper_Bundle |
| Symfony Serializer | [Symfony Serializer](mapping/README.md#symfony-serializer) | [Mapper](../src/Mapper) | Mapper_Bundle |
| Normalization, custom types or generated normalizers | [Mapping](mapping/README.md) | [Mapper](../src/Mapper) | Mapper, Mapper_Compiler, Mapper_Bundle |
| Schema comparison, renames or migration generation | [Schema](schema/README.md) | [Schema](../src/Schema) | Schema |
| Cache invalidation, tagged batches or resumable refresh work | [Cache refresh](cache-refresh/README.md) | [CacheRefresh](../src/CacheRefresh) | CacheRefresh, CacheRefresh_Postgres |
| Flush ordering, transaction boundaries, nested work or shared in-memory storage | [Transactions](transactions/README.md) | [UnitOfWork](../src/UnitOfWork) | ultra/transaction, ultra/unit-of-work, ultra/in-memory-storage |
| Symfony assembly or extension registration | [UltraBundle](../src/Symfony/Bundle/UltraBundle.php), [ContainerExtension](../src/Symfony/Container/ContainerExtension.php), then the affected context's integration page | [Symfony](../src/Symfony) | SymfonyBundle, Container |
| Instants, dates, times, timezones, durations or clocks | [Time](time/README.md) | [Time](../src/Time) | Time |
| Shared compiler helpers | Current contracts and tests in [CodeGeneration](../src/CodeGeneration) | [CodeGeneration](../src/CodeGeneration) | CodeGeneration |
| Installing Ultra, setup, tooling or test execution | [Development](development.md) | [Testing](../src/Testing) | Root package, root tooling, Testing, ultra/testing-postgres |
| Functional tests with in-memory Ultra storage across Symfony kernel reboots | [In-memory test sessions](testing/in-memory.md) | [Testing](../src/Testing) | ultra/testing-in-memory |
| Running or comparing benchmarks | [Benchmark tooling](development.md#benchmarks); for EventStore scenarios or GIN maintenance, [Postgres workloads](event-sourcing/postgres.md#benchmarks) | [Testing](../src/Testing), [EventSourcing](../src/EventSourcing) | Root tooling, EventStore_Postgres |
| CI workflows or service startup | [Continuous integration](development.md#continuous-integration), then [documentation changes](development.md#documentation-changes) | [Testing](../src/Testing) | Root tooling |
| Reviewing changes | [Review workflow](development.md#reviewing-changes), then the affected context contract | Affected context | Affected packages |

## Source layout

`src/<Context>/` is the unit of navigation and verification. Its role directories contain independent Composer packages; `Tests/` owns guarantees across those packages. For example:

```text
src/Mapper/
  Runtime/       # ultra/mapper
  Compiler/      # ultra/mapper-compiler
  Symfony/       # ultra/mapper-bundle
  Tests/         # runtime, compiler and Symfony guarantees
```

Package roles follow the context's responsibilities. EventSourcing includes Events, EventStore, State, Compiler and Postgres; StoredState includes StateStore, MappedTable and Symfony. These are package directories within their owning contexts, not repository-wide technical layers.

Package names, namespaces and dependency declarations remain independent of context directory names. Each package's `composer.json` owns its dependencies and local autoloading. Root [autoload mappings](../composer.json) locate production code and, separately, test namespaces. Example applications discover packages through the path repository `../../src/*/*`.

Guarantee suites and fixtures live outside package directories. A context can use test subdirectories for a distinct family of guarantees or shared setup, such as `MessageHandling/Tests/Stateful` or `StoredState/Tests/MappedTable`. Shared support remains in [Testing](../src/Testing). Contracts stay in `docs/`; use this routing table rather than duplicating them beside the code.

## Reference ownership

- [AGENTS.md](../AGENTS.md) owns contributor rules.
- [Development](development.md) owns setup, verification and review workflows.
- Context pages own current behavior and caller responsibilities; implementation and tests resolve discrepancies.
- [GLOSSARY.md](../GLOSSARY.md) owns canonical vocabulary.
- [ADRs](adr/README.md) own architectural rationale. Read them when changing the relevant boundary, especially [compilation versus runtime](adr/0002-prefer-compiled-runtime-code.md).
- [TODO](../TODO.md) owns planned work. An open direction is not a current guarantee.

Read related contexts when a change crosses their boundary: decisions use persistence contracts, asynchronous delivery uses transaction contracts, and projections use event-store and cache-refresh contracts. Example setup and scenarios remain under `examples/`.
