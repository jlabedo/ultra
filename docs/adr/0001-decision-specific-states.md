# Decision-specific states without mandatory aggregate roots

Choose the [consistency boundary](../../GLOSSARY.md#consistency-boundary) for each decision.
Two decisions about the same entity can depend on different facts. A fixed aggregate
would couple their conflict checks even when those facts are independent.

[Event-sourced states](../event-sourcing/states.md) follow Dynamic Consistency Boundary
principles by selecting relevant history. [Stored states](../stored-state/README.md)
apply the same idea to current rows and support simple CRUD without a full ORM.
Both rely on optimistic checks. The [caller](../message-handling/stateful.md#consistency-responsibilities)
accounts for dependencies outside the signature.
