# Documentation routing

## Task routing

Start with the behavior you are changing. Follow a second contract when the change crosses
a boundary, such as a decision that relies on a query guard or an append that schedules a projection.
For runnable applications, choose an [example by use case](../README.md#examples).

### Messages and persistence

| Task | Contract or entry point | Source |
| --- | --- | --- |
| Routing, advice, handlers or message context | [Message handling](message-handling/README.md) | [MessageHandling](../src/MessageHandling) |
| Decision effects, state injection or derived IDs | [Consistency](message-handling/stateful.md#consistency-responsibilities), [Send](message-handling/stateful.md#commands-as-decision-effects) or [bindings](message-handling/decisions.md) | [MessageHandling](../src/MessageHandling) |
| Testing a decision's returned effects or violations in isolation | [Isolated decision tests](message-handling/decisions.md#test-a-decision-in-isolation) | [MessageHandling](../src/MessageHandling) |
| Testing decisions through the compiled buses, stores and worker | [Decision integration tests](message-handling/decision-scenarios.md) | [MessageHandling](../src/MessageHandling) |
| Modeling a saga that remembers progress across events | [Sagas](message-handling/sagas.md) | [MessageHandling](../src/MessageHandling), [StoredState](../src/StoredState) |
| Stable message types and `MessageTypeMap` | [Persistent message types](message-handling/async.md#persistent-message-types) | [MessageHandling](../src/MessageHandling) |
| Async dispatch, queue delivery, outbox or deployment compatibility | [Async delivery](message-handling/async.md) | [MessageHandling](../src/MessageHandling) |
| Event queries, checkpoints, append conditions or state replay | [Queries and checkpoints](event-sourcing/event-store.md), [state loaders](event-sourcing/states.md) or [PostgreSQL](event-sourcing/postgres.md) | [EventSourcing](../src/EventSourcing) |
| Personal data, PII, typed references, category erasure or reading personal fields in SQL | [Personal data](personal-data/README.md), [value objects](personal-data/README.md#map-value-objects), [decision effects](personal-data/README.md#return-personal-data-effects), [indexed search](personal-data/README.md#search-a-postgresql-projection), [joins and aggregates](personal-data/README.md#join-personal-fields-in-postgresql), [projection copies](personal-data/README.md#copies-and-projections) | [PersonalData](../src/PersonalData) |
| State mapping, collections or optimistic row expectations | [Read protection](stored-state/README.md), [attributes](stored-state/mapping.md) or [owner collections](stored-state/mapping.md#owner-collections) | [StoredState](../src/StoredState) |
| Event registration and guarantee suites | [Event sourcing](event-sourcing/README.md) | [EventSourcing](../src/EventSourcing) |
| Row buffering, row-set reconciliation, mapped keys or storage adapters | [Mapped Table](stored-state/mapped-table.md) | [StoredState](../src/StoredState) |
| Inspecting a row-set plan and its executed PostgreSQL queries | [SQL inspection](stored-state/mapped-table.md#sql-inspection), then [standalone scenarios](../examples/mapped-table-sql/README.md) | [StoredState](../src/StoredState), [Testing](../src/Testing) |
| Set-based invariants, query observations or cooperative locking | [Query guards](stored-state/query-guards.md) | [StoredState](../src/StoredState) |
| Manual SQL expectations or explicit guards | [Manual queries](stored-state/manual-queries.md) | [StoredState](../src/StoredState) |

### Read models and infrastructure

| Task | Contract or entry point | Source |
| --- | --- | --- |
| Projection handlers, ordering, checkpoints or replay | [Projections](projections/README.md) | [Projection](../src/Projection) |
| Register or consume an asynchronous PostgreSQL projection | [PostgreSQL asynchronous projections](projections/README.md#postgresql-asynchronous-projections) | [Projection](../src/Projection), [CacheRefresh](../src/CacheRefresh) |
| Cache invalidation, tagged batches or resumable refresh work | [Cache refresh](cache-refresh/README.md) | [CacheRefresh](../src/CacheRefresh) |
| Normalization, custom types or generated normalizers | [Generation](mapping/README.md), [class identity](mapping/README.md#isolate-generated-classes) or [custom normalizers](mapping/README.md#custom-normalizers) | [Mapper](../src/Mapper) |
| Controller DTOs without Serializer, MapQueryString or MapRequestPayload | [Mapper value resolver](mapping/README.md#controller-arguments-without-symfony-serializer) | [Mapper](../src/Mapper) |
| Symfony Serializer | [Symfony Serializer](mapping/README.md#symfony-serializer) | [Mapper](../src/Mapper) |
| Dynamic filters, joins and parameterized SQL fragments | [SQL composition](sql/README.md) | [Sql](../src/Sql) |
| PostgreSQL sessions, adapters and futures | [Sessions and futures](postgres/session.md) | [Postgres](../src/Postgres) |
| PostgreSQL connections, pipelining or DBAL driver | [PostgreSQL driver](postgres/README.md) | [Postgres](../src/Postgres) |
| Schema comparison, renames or migration generation | [Schema](schema/README.md) | [Schema](../src/Schema) |
| Flush ordering, transaction boundaries, nested work or shared in-memory storage | [Transactions](transactions/README.md) | [UnitOfWork](../src/UnitOfWork) |
| Symfony assembly or extension registration | [UltraBundle](../src/Symfony/Bundle/UltraBundle.php), [ContainerExtension](../src/Symfony/Container/ContainerExtension.php), then the affected context's integration page | [Symfony](../src/Symfony) |
| Instants, dates, times, timezones, durations or clocks | [Time](time/README.md) | [Time](../src/Time) |
| Shared compiler helpers | Current contracts and tests in [CodeGeneration](../src/CodeGeneration) | [CodeGeneration](../src/CodeGeneration) |

### Verification and maintenance

| Task | Contract or entry point | Source |
| --- | --- | --- |
| Installing Ultra, setup, tooling or test execution | [Installation](development.md#installing-in-an-application), [setup](development.md#setup) and [check selection](development.md#verification) | [Testing](../src/Testing) |
| Functional tests with in-memory Ultra storage across Symfony kernel reboots | [In-memory test sessions](testing/in-memory.md) | [Testing](../src/Testing) |
| Worker coordination, test tooling or fixture isolation | [Testing guarantees](../src/Testing/Tests/README.md) | [Testing](../src/Testing) |
| Running or comparing benchmarks | [Benchmark tooling](development.md#benchmarks) or [EventStore workloads and GIN maintenance](event-sourcing/postgres.md#benchmarks) | [Testing](../src/Testing), [EventSourcing](../src/EventSourcing) |
| CI workflows or service startup | [Continuous integration](development.md#continuous-integration) | [Testing](../src/Testing) |
| Changing documentation or committing | [Link verification](development.md#documentation-changes) or [commit format](development.md#commit-messages) | Repository |
| Reviewing changes | [Review workflow](development.md#reviewing-changes), then the affected context contract | Affected context |

### Research and proposals

Use these records to reproduce experiments or evaluate alternatives. Current guarantees live in the contracts above.

| Task | Contract or entry point | Source |
| --- | --- | --- |
| Comparing Ultra’s event store with Marten or exploring related features | [Marten comparison](research/marten-ultra-event-store.md) | [EventSourcing](../src/EventSourcing), [Projection](../src/Projection) |
| Preparing a MappedTable rewrite or reproducing its performance reference | [Rewrite preparation](research/mapped-table-rewrite-reference.md) | [StoredState](../src/StoredState) |
| Choosing between grouped SQL and PostgreSQL pipelines for decisions and flushes | [Store reads and validation](research/postgres-store-pipelines.md) | [StoredState](../src/StoredState), [EventSourcing](../src/EventSourcing), [MessageHandling](../src/MessageHandling) |
| Designing cache families and projection refresh | [Architecture](adr/0006-cache-families.md), then [execution diagrams and examples](research/cache-refresh-projections.md) | [Projection](../src/Projection), [CacheRefresh](../src/CacheRefresh) |

## Source layout

Each `src/<Context>/` contains role packages and a shared `Tests/` directory.
Look up package names, dependencies and local autoloading in the role's `composer.json`.
The [root manifest](../composer.json) maps production and test namespaces separately.
Examples resolve local packages through `../../src/*/*`. Integration applications live in
[tests](../tests) and shared fixtures in [Testing](../src/Testing).

## Reference ownership

- [AGENTS.md](../AGENTS.md) owns the contributor workflow.
- [Development](development.md) owns setup, verification, review and [commit conventions](development.md#commit-messages).
- Context pages own current behavior and caller responsibilities; implementation and tests resolve discrepancies.
- [GLOSSARY.md](../GLOSSARY.md) owns canonical vocabulary.
- [ADRs](adr/README.md) own architectural rationale. Read them when changing the relevant boundary, especially [compilation versus runtime](adr/0002-prefer-compiled-runtime-code.md).
- [TODO](../TODO.md) owns planned work. An open direction is not a current guarantee.
- [Examples](../README.md#examples) own application setup and scenarios.

Edit the owner once and link to it from other pages. Add a task row for each new context
or independent branch. Keep planned work separate from current guarantees.
