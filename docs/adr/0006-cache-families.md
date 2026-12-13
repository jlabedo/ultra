# Treat projections as cache families

**Pilot in progress.** The single projection work and [shared calculation contracts](../cache-refresh/README.md#incremental-refresh-by-tag) are implemented.
The executor uses existing text keys and scope identifiers. Each handler chooses its traversal page size.
The [common flush coordinator](../cache-refresh/README.md#refresh-after-source-writes) handles resolved requests. Typed routing remains proposed. [ADR 0005](0005-asynchronous-refresh.md) remains in force.
For deployed behavior see [Cache refresh](../cache-refresh/README.md) and
[Projections](../projections/README.md). The [design notebook](../research/cache-refresh-projections.md)
compares the two execution paths and works through the PHP examples.

## Decision to evaluate

Move the choice of when to refresh a scope from Projection to CacheRefresh.
A family defines how to calculate a view. A projection is the family that
calculates it by replaying EventStore history. A customer total can instead
be recalculated from current rows. Both can run in either mode.

The unit of freshness is a [refresh scope](../../GLOSSARY.md). A synchronous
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
| UnitOfWork integration | Compose the existing ordered source group followed by the invalidation drain. Isolate materialization buffers from application buffers. |
| Symfony integration | Compile subscriptions, validate identifiers, family names and mode overrides, and assemble handlers. Dynamic routes may query flushed data. |
| Optional MappedTable integration | Derive source tags from final plans where the key is sufficient. Keep explicit invalidation available independently. |

Keep the generic transaction runner unaware of cache policy. Use a batch
execution port in CacheRefresh so standalone SQL handlers can participate
without installing a container or Mapper. An integration can supply the
[existing transaction runner](../../src/UnitOfWork/Runtime/TransactionalUnitOfWorkRunner.php)
for buffered writes. A tag producer never needs work IDs or a worker.

## Proposed PHP boundary

Applications emit typed tags. Compile simple selectors and batched custom
routes into the same target representation. The destination family is bound
by the route. An empty key denotes its single instance. A null scope requests
a traversal. Capture stable identifier values before returning to the producer.
Persist the resolved target, keeping the PHP type of the tag out of storage.

```php
interface Invalidations
{
    public function invalidate(object $tag, object ...$others): void;
}

final readonly class RefreshTarget
{
    /**
     * @param list<string> $key
     * @param non-empty-list<string>|null $scope
     */
    private function __construct(public array $key, public ?array $scope) {}

    /** @param list<string> $key */
    public static function traversal(array $key = []): self
    {
        return new self($key, null);
    }

    /**
     * @param list<string> $key
     * @param string|non-empty-list<string> $scope
     */
    public static function scope(array $key, string|array $scope): self
    {
        return new self($key, is_string($scope) ? [$scope] : $scope);
    }
}
```

The [application examples](../research/cache-refresh-projections.md#proposed-php-api-by-example)
use convenience factories and unwrapped single-part scopes. Internally use
one ordered tuple representation. Use lists of cursor entries to preserve
numeric string identifiers and distinguish a missing update from a deletion.

```php
final readonly class ScopeCursor
{
    /** @param non-empty-list<string> $scope */
    public function __construct(public array $scope, public ?string $cursor) {}
}

final readonly class ScopeBatch
{
    /**
     * @param list<string> $key
     * @param non-empty-list<ScopeCursor> $scopes
     */
    public function __construct(
        public array $key,
        public ?string $globalCursor,
        public array $scopes,
    ) {}
}

final readonly class ScopeResult
{
    /** @param list<ScopeCursor> $updates */
    public function __construct(
        public array $updates = [],
        public bool $scheduleTraversal = false,
    ) {}
}

interface TargetedRefresh
{
    public function refreshScopes(ScopeBatch $batch): ScopeResult;
}

interface TraversalContext
{
    /** @return list<string> */
    public function key(): array;
    public function cursor(): ?string;
    public function batchSize(): int;

    /**
     * @param non-empty-list<non-empty-list<string>> $scopes
     * @return non-empty-list<ScopeCursor>
     */
    public function lockScopes(array $scopes): array;
}

final readonly class TraversalResult
{
    /** @param list<ScopeCursor> $updates */
    public function __construct(
        public ?string $cursor,
        public bool $more,
        public array $updates = [],
    ) {}
}

interface Traversal
{
    public function traverse(TraversalContext $pass): TraversalResult;
}
```

These are executor contracts. An adapter for a void application method
returns an empty result. A family can implement just the capabilities it
uses. Reject a traversal route or follow-up request for a family without a
traversal. A targeted-only cache needs explicit seeding for pre-existing rows.

- A targeted batch completes its scopes even when it reads several pages.
  It cannot move the global cursor. Omitted local updates preserve progress,
  null removes it, and an empty binary string remains a valid cursor.
- A traversal runs on a worker and returns one page of progress. It may keep
  its cursor on completion. Load local progress under locks for the scopes
  discovered on that page. Accept updates only for locked scopes of this key.
- Separate a new traversal request from a continuation. A new request during
  a pass can require another pass. A pending traversal never cancels a scope
  correction. See [the correction behind the cursor](../research/cache-refresh-projections.md#corrections-during-construction).

## Transaction and concurrency rules

1. Preserve [ordered flush](0003-defer-transactions-to-ordered-flush.md). The
   buffered append locks affected partitions and persists events during source
   flush. Finish all source writes before recalculating views. A direct append
   drains its own targets before returning. A worker executes its reserved
   input directly. Each entry point owns a separate pending tag buffer.
2. Resolve dynamic routes after the producing batch flushes. Deduplicate
   (family, key, scope) within one wave. Keep requests from distinct commits
   and their receipt associations. Flush each materialization batch before
   saving its progress. Drain emitted tags in the next wave. Never re-enter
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

## Scope of the pilot

Keep `partitionBy` and remove projection bucket routing, splits, merges and
range rotation. One global checkpoint per projection simplifies replay and
leaves one worker at a time for that projection. Preserve independent business
keys such as (account, qualification). EventStore concurrency buckets used for
append conditions are a separate mechanism.

Limit composition to acyclic dependencies. A wave bound can stop a runaway
transaction. It cannot stop a loop through durable requests. Before enabling
unrestricted producers, decide how to validate dependencies across workers.
Allow a scope to reappear in a later wave when another input has changed.

Three cases must be challenged before rollout.

- **Concurrent route discovery.** If evidence changes while a qualification
  is created, each transaction could miss the other. The Compliance source
  projection serializes events by account. Independent producers need equivalent
  serialization before lookup or a proven reconciliation protocol.
- **Partial reconstruction.** A downstream view may faithfully reflect an
  incomplete upstream view. Isolate replacement chains until ready for readers.
  Finishing a traversal alone does not establish that corrections have drained.
- **Throughput and contention.** Compare backlog drain time, targeted p95
  latency and lock waits against the existing implementation with identical
  data and worker counts. Exercise late locks across waves and retry after
  rollback. Faster row writes alone cannot establish that one worker suffices.

## Migration and recovery

The pilot requires a cutover rehearsal before rollout. Keep the
[existing storage layout](../../src/CacheRefresh/Postgres/PostgresCacheRefreshSchema.php)
for the first experiment. Separate the executor change from a schema rewrite.

1. Inventory works, checkpoint ranges, local progress, pending requests,
   deferred retries, continuations and live receipts. Identify all readers,
   writers and downstream families sharing a view. Test conversion on a copy.
2. Quiesce producers and workers for the affected chain before changing lock
   identities. Snapshot source position, views and refresh storage consistently.
   Inspect [legacy progress](../projections/README.md#upgrading-existing-projections)
   with the old release before retiring its range decoder.
3. For an unchanged projection with one full range and a valid plain checkpoint
   or null, retain the work ID and cursor. An adapter can map the implicit key
   to the legacy key. Preserve the existing partition encoding or translate
   local cursors, locks and pending targets together. Round-trip family-specific
   keys and scopes before switching writers. Reject ambiguous mappings.
4. A single merged work can still contain several checkpoints. For split or
   divergent progress, rebuild into fresh tables under a distinct family.
   Choosing the maximum can skip events. Rewinding a populated view can apply
   events twice. Keep old requests and receipts with their original handler
   until satisfied or explicitly retired. Never mark them ready by deletion.
5. Compare replay against a clean reference, including gaps and corrections
   behind the cursor. Switch readers only after the replacement catches up
   through the agreed source boundary and dependent requests complete. Resume
   compatible producers and workers together. Before reopening writes, rollback
   can restore the snapshot. After new commits, reconcile from the authoritative
   source before reverting readers. Never restore stale progress over new writes.

Track implementation and verification in [TODO](../../TODO.md#cache-et-projections).
