# Architectural decisions

| Boundary being changed | Decision | Current contract |
| --- | --- | --- |
| Which facts protect a decision | [0001 · Decision-specific states](0001-decision-specific-states.md) | [Consistency responsibilities](../message-handling/stateful.md#consistency-responsibilities) |
| What to compile or generate | [0002 · Compiled runtime code](0002-prefer-compiled-runtime-code.md) | [Mapper](../mapping/README.md) and [compiled routing](../message-handling/README.md#compiled-artifacts) |
| When to open a transaction | [0003 · Ordered flush](0003-defer-transactions-to-ordered-flush.md) | [Transaction ownership](../transactions/README.md#recommended-ownership) |
| When to refresh a read model | [0006 · Cache families](0006-cache-families.md) | [Cache refresh](../cache-refresh/README.md) and [projections](../projections/README.md) |
| Erasure and event history | [0007 · Keep personal values outside the event journal](0007-personal-data-references.md) | [Personal data](../personal-data/README.md) |

## Historical decisions

For the former reconstruction and activation protocol, read [0004](0004-synchronous-projections.md).
[0005](0005-asynchronous-refresh.md) replaced that protocol with transactional invalidations.
[0006](0006-cache-families.md) revised scheduling and work identity, retaining worker replay.
