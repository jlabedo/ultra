# Ultra

Ultra provides composable application building blocks. Message handling is the primary application-facing API, while many building blocks can also be used independently.

## Language

**State**:
A representation of the information needed for a decision or a read. A state does not necessarily represent a complete domain entity or an aggregate root.
_Avoid_: Aggregate as a synonym for state.

**Event-sourced state**:
A state reconstructed from the history of relevant events.

**Stored state**:
A state represented by its persisted current values.

**Saga**:
A process that uses persisted progress to decide what to do when an event arrives. Each instance has a business identity that ties related events to the same decision state.

**Read model**:
Persisted data maintained to answer a set of application queries. A read model can be maintained by applying events or by recalculating it from current source state.

**Invalidation tag**:
A producer's identifier for source data whose change can make one or more cached results stale.

**Refresh scope**:
The extent of a requested refresh, which can include the entire cached result. The calculation determines which source data to visit within that scope.

**Refresh cursor**:
A position from which a refresh calculation can resume, including after a completed pass. The calculation defines its meaning and decides whether to retain it for the next pass.

**Consistency boundary**:
The information whose concurrent modification must invalidate a decision. It can vary from one decision to another and can include dependencies beyond the states declared in the handler signature.

**Stream**:
An ordered, filtered sequence of events. Filters currently select events by domain identifiers and event names.

**Async delivery attempt**:
One reservation of an asynchronous message. An attempt counts even if the message cannot be decoded or the lease expires before the worker reports an outcome.

**Dead letter**:
An asynchronous message quarantined after its attempt budget is exhausted. It retains its envelope and terminal failure details for inspection and replay.

**Data subject**:
The identity under which all personal information can be erased together. A subject can occur in many streams and one event can concern several subjects.

**Personal data category**:
A name grouping versions that can be erased together for one subject, such as a customer's addresses.

**Personal data reference**:
An identifier for one historical value belonging to one subject and category. `Reference<T>` describes the expected value type to static analyzers. The [reference ID](docs/personal-data/README.md#reference-ids) continues to identify that version after erasure.
