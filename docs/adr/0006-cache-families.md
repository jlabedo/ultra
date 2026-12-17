# Treat projections as cache families

This decision extends [ADR 0005](0005-asynchronous-refresh.md) with synchronous targeted
refresh and replaces mutable layouts with fixed instances. For implementation details,
follow [typed invalidations](../cache-refresh/README.md#typed-invalidations) or
[projection checkpoints](../projections/README.md#partition-and-traversal-checkpoints).
For a worked example, compare the [two schedules](../research/cache-refresh-projections.md#one-append-two-possible-schedules).

## Decision

A family defines how to calculate a view. A projection is the family that
calculates it by replaying EventStore history. A customer total can instead
be recalculated from current rows. Both can run in either mode.

The unit of freshness is a [refresh scope](../../GLOSSARY.md#refresh-scope). A synchronous
family finishes affected scopes in the transaction that changes its source.
For a source produced by a worker, that means the worker transaction. The
original command may have committed earlier. An asynchronous family records
the resolved requests atomically with the source change.

```text
   application writes      EventStore append       materialization writes
            |               lock before append                |
            +-----------------------+-------------------------+
                                    |
                      flush source writes once
                      resolve remaining routes
                                    |
                   +----------------+----------------+
                   |                                 |
            synchronous scopes           async scopes and traversals
                   |                        persist requests
                   |                                 |
                   |                         worker reserves batch
                   +----------------+----------------+
                                    |
                     calculate in caller's transaction
                     flush output and save progress
                     process dependent invalidations
```

Arrows across the request store cross a commit boundary. All other steps
stay within the entry point's transaction. No handler commits independently.

## Ownership

| Owner | Responsibility |
| --- | --- |
| CacheRefresh runtime | Collect invalidations, group targets, choose timing, run batches and carry progress and receipts. Keep storage identities private. |
| In-memory and PostgreSQL backends | Coordinate work, lock scopes, store opaque cursors and durable requests where supported, preserve retry and receipt state. |
| Projection | Extract event routes, lock partitions before sequence assignment, replay persisted events in partition order and interpret checkpoints including gaps. |
| UnitOfWork integration | Drain invalidations after source writes. Reuse shared participants to persist calculation results. |
| Symfony integration | Compile subscriptions, validate identifiers, family names and mode overrides, and assemble handlers. Dynamic routes may query flushed data. |
| Proposed MappedTable tag producer | Derive source tags from final plans where the key is sufficient. Keep explicit invalidation available independently. |

Keep the generic transaction runner unaware of cache policy. Use a batch
execution port in CacheRefresh so standalone SQL handlers can participate
without installing a container or Mapper. An integration can supply the
[shared unit of work](../../src/UnitOfWork/Runtime/UnitOfWork.php)
for buffered writes. A tag producer never needs work IDs or a worker.

## Calculation and routing

A producer emits [typed invalidations](../cache-refresh/README.md#typed-invalidations).
Compilation maps exact tag classes to selectors or batched lookups. Keep tag objects
local so renaming a class cannot strand pending work. Persist resolved scopes and
traversals. Use an ordered list of strings encoded as JSON for the instance key,
a text scope per target and opaque binary cursors. This keeps domain normalization
outside the storage layer and preserves numeric string identifiers.

[Targeted refresh and traversal](../cache-refresh/README.md#incremental-refresh-by-tag)
are independent capabilities. A targeted refresh brings every requested scope to
completion and can ask for a follow-up traversal. A traversal advances at most one
page and chooses its own page size. Keep corrections independent of a pending pass.
See [the correction behind the cursor](../research/cache-refresh-projections.md#corrections-during-construction).

## Transaction and concurrency rules

1. Preserve [ordered flush](0003-defer-transactions-to-ordered-flush.md). The
   buffered append locks affected partitions and persists events during source
   flush. Finish all source writes before recalculating views. A direct append
   drains its own targets before returning. A worker executes its reserved
   input directly. Each entry point owns a separate pending tag buffer.
2. Resolve dynamic routes after the producing batch flushes. Deduplicate
   (family, key, scope) within one wave. Keep requests from distinct commits
   and their receipt associations. Persist output and progress in the same
   transaction before resolving downstream routes. Drain emitted tags in the next wave. Never re-enter
   the application runner. See [the full sequence](../research/cache-refresh-projections.md#flush-orchestration).
3. Serialize worker batches per instance. Synchronous writes bypass the work
   reservation, so protect shared output by scope in both paths. Acquire known
   locks in stable order. For mutable rows, discover candidate keys, lock them
   and reread values before calculation. A projection can load immutable events
   first, then lock partitions and exclude sequences covered by local progress.
4. Commit output, progress, consumed inputs and child requests together.
   A synchronous failure aborts the source transaction. In a PostgreSQL worker
   keep the chain inside the batch savepoint so a failed chain can defer the
   original request. A transaction-level failure propagates to the owner.
   Clear all abandoned buffers even when no SQL was issued.
5. Keep [receipt semantics](../cache-refresh/README.md#waiting-for-your-own-writes)
   scoped to requests captured in the operation. A synchronous child commits
   with its parent. A later worker's asynchronous children are outside the
   original receipt. A targeted receipt can finish before consolidation.
   Explicitly tracked traversal requests follow their continuations.

## Consequences

One fixed work per projection preserves partition ordering and gives each journal
a single checkpoint. Consolidation runs on one worker per projection. Independent
business keys still run concurrently. This removes layout locks and the need to
reconcile divergent range checkpoints. The storage format assumes fresh tables.
EventStore concurrency buckets for append conditions remain independent.

Typed families declare their emitted tags. Compilation checks the graph including
asynchronous edges. The wave bound also protects a transaction from runaway
low-level invalidations. Direct requests bypass graph validation.

When routes depend on mutable data, serialize related changes before lookup.
Compliance uses the account partition to order evidence and qualification changes.
A downstream result can reflect a partially rebuilt source. Keep replacement chains
isolated until ready for publication. Traversal completion alone does not establish
that all targeted corrections have drained.
