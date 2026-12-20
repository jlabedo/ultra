# State Store

`StateStore` hydrates typed readonly states through Mapper and buffers changes in
[MappedTable](mapped-table.md). Choose a read by the facts that must still hold at flush.

| Decision depends on | Read | Protection |
| --- | --- | --- |
| Display only | `load()`, `loadMany()` or `exists()` | None |
| Root presence | `observeExists()` | Creation or deletion |
| State values and collection membership | `observe()` or `observeMany()` | Item keys and optimistic columns of the root and each item |
| Rows selected by a predicate | [Query guard](query-guards.md) | Replay under cooperative locks |

Inside a [unit of work](../transactions/README.md#unitofwork), ship the
[example order](../../src/StoredState/Tests/Support/States.php) only if it exists.
For an absent order, the observation still needs a check at flush.
Set [`protectAbsentKeys: true`](mapped-table.md#protecting-absent-keys) on the orders table's `RowMapping`.

```php
$state = $stateStore->observe(OrderState::class, 'order-123')->await();
if (null !== $state) {
    $stateStore->save($state->withOrderStatus('shipped'));
}
```

## Mapping and integration

- For attributes, identifiers, embedded values and collections, read [state mapping](mapping.md).
- For adapter plans and row-level reconciliation, read [MappedTable](mapped-table.md).
- For service discovery and container compilation, read [Symfony integration](symfony.md).

## Scoped states

For a [scoped table](mapped-table.md#row-scope), declare `new RowMapping(scope: ['organization_id'])`
in the table attributes and keep `#[StateId]` on the global ID.
Map each scope column to a regular property on every root state for that table.
Use property names in the store, even with a custom column name.

```php
#[State(tableId: 'products')]
final readonly class Product
{
    public function __construct(
        #[StateId(column: 'id')] public string $productId,
        public string $organizationId,
        public string $name,
    ) {}
}

$scope = ['organizationId' => $organizationId];
$product = $store->observe(Product::class, $productId, scope: $scope)->await();
```

Pass the same argument to `load()`, `loadMany()`, `exists()`, `observeExists()`, `observeMany()`,
`expectMissing()` and `delete()`. A batch can share one scope. Mapper normalizes
value objects. A missing result means there is no visible row in this organization.
The primary key may already exist elsewhere.

`save()`, `expect()`, `lock()` and `deleteState()` take the scope from the state.
The lock uses the same canonical ID and scope as the row lookup, including for UUIDs.
Scope matching always applies, including for properties with `optimistic: false`.
Collection items inherit the scope from their owner. Map the scope on both tables
and leave the inherited columns out of the item properties.

[Decisions and readers](../message-handling/decisions.md#stored-state-scope) obtain
the scope from the message. The application must authorize the requested organization
and supply the intended scope on returned effects.

## Reads and observations

`load()` and `observe()` return `Future<T|null>`. Their `Many` variants return
`Future<list<T|null>>`. Both presence checks return `Future<bool>`. Call `await()`
to obtain each value, including with in-memory storage. Writes remain synchronous.

`load(StateClass::class, $id)` resolves to the unit of work's current view without registering expectations.
`exists(StateClass::class, $id)` checks only the root row's presence in that view, without expectations,
hydration or collection reads. It selects identifier columns and sees buffered inserts and deletions.
Use it for informational reads; use an observation when the result must protect a later decision.
`observe(StateClass::class, $id)` resolves to the same typed state or null. For an existing state it observes
root presence, the complete set of item keys in each collection and the optimistic columns read from
storage on the root and each item. A concurrent change to an observed item value causes a
`ConcurrencyException` at flush even if the collection still has the same keys.
For a missing state it registers `expectMissing(StateClass::class, $id)`. A later save is an insert,
and a competing creation causes a concurrency conflict.

`loadMany(StateClass::class, $ids)` reads the roots of one class and scope together.
It returns typed states or nulls in input order, including repeated identifiers.
`observeMany()` adds the same checks as `observe()`. PostgreSQL groups each collection
by the distinct visible owners that need storage, in batches of up to 256 owners.
An empty observed collection still protects membership.

Submit independent reads together in a [pipeline](../postgres/session.md#batching-store-reads).
Await the results before using their values or leaving the unit of work. Mutating
a row set or checking it for pending changes finishes outstanding reads on that set.
The flush resolves outstanding observations, including collection checks, before
building write plans. Awaiting a read directly also surfaces hydration errors at
the call site.

`observeExists(StateClass::class, $id)` resolves to a boolean and observes only the root row's
presence or absence. It selects the identifier columns, without hydrating the state or loading
its collections. Column changes and collection changes do not invalidate this observation;
a competing deletion or creation does. It sees buffered writes and retains earlier expectations.
Use it for references whose existence is the only dependency. Use `observe()` when the decision
also depends on values or collection membership.

The presence check also applies to states containing only an identifier or having no optimistic columns.
Columns marked `optimistic: false` remain excluded from value comparisons. Scalar and composite identifiers use
the same mapping and validation as `load()`.

Observation acquires no database lock during the read and writes nothing by itself. Its expectations count as
pending work, are checked at flush even without a save, and are consumed by a successful flush or discarded by
`clear()`. Before flush, repeated observations see buffered inserts and updates while retaining the original
expectations against storage. The caller still handles
a null result and chooses any manual guards required for set-based rules.

If the decision can leave the row absent, enable
[absent key protection](mapped-table.md#protecting-absent-keys) on its table.

## Save Semantics

- `save($state)` buffers an upsert for the mapped row
- `expect($loadedState)` registers the supplied state's root presence, collection membership and optimistic root and item values. Flush checks them even if the state is never saved.
- `expectMissing(StateClass::class, $id)` buffers an optimistic expectation that the mapped row is still absent, also checked at flush
- a later `save(...)` against the same mapped row uses the buffered expectation automatically
- [Collection expectations](mapping.md#owner-collections) survive subsequent saves, including removal of an observed item.
- the [MappedTable coordinator](mapped-table.md#coordinated-flush) flushes compiled state mappings and direct row-set writes together

State classes targeting the same physical table and complete key mapping share the container's
`MappedRowSet`. Each state class reads and writes the columns it maps. See [Symfony integration](symfony.md)
for the required definitions and [mapping](mapping.md) for column and collection attributes.

## Deletion

`delete(StateClass::class, $id)` buffers deletion of the root row and empties the collections declared by that
state class for this owner. It accepts the same scalar and composite identifiers as `load()`, validates their
types, and reads neither the state nor its collections. It also works when stored values cannot hydrate that
state representation.

```php
if (null !== $stateStore->observe(OrderWithLinesState::class, 'order-123')->await()) {
    $stateStore->delete(OrderWithLinesState::class, 'order-123');
}
```

When you have a mapped instance, `deleteState($state)` uses its normalized identifier for the same
operation. A [decision can return `new Delete($state)`](../message-handling/stateful.md#deleting-stored-states).

Deletion retains all previously registered expectations, including those registered through another state view
of the same mapped row. Use `observe()`, or `load()` followed by `expect()`, before deletion to protect
collection membership and optimistic values on the root and its items. Without these expectations,
deletion only requires the root to exist at flush. It also removes items added or changed before flush.
A missing or concurrently deleted root causes `ConcurrencyException`.
When absence was already expected, deletion only checks that absence; it also cancels a buffered insertion made
after that expectation while retaining the check against competing creation.

`load()` and presence observations immediately see the buffered deletion, while storage changes only at flush.
Deletion supersedes buffered updates and collection saves for that owner. Repeating deletion is allowed. A later
`save()` of the deleted row, including through another view sharing its mapped key, throws `ConcurrencyException`
until that deletion is successfully flushed or discarded by `clear()`. A successful flush consumes the deletion
and its expectations, allowing a fresh decision and save, including new collections. See the
[unit-of-work lifecycle](../transactions/README.md#core-contract).

Flush acquires query guards and replays queries before applying any deletion. For compiled state mappings,
the declared MappedTable owner dependencies order child cleanup before parent deletion and parent writes before
child writes.
This ordering supports immediate foreign keys from collection rows to their owner without database cascades.
Use one surrounding transaction: a conflict on either the parent or its collections requires rollback of the
whole flush, followed by `clear()`, as described in [transactions](../transactions/README.md).

The supplied state class defines which collections are deleted. Collections exposed only by other state classes
and unrelated referencing tables are not discovered or cascaded by StateStore; use a representation declaring
the owned collections when deleting their parent. Deletions and collection cleanup participate in the declared
[query guards](query-guards.md), with the same requirements for observing a non-identifier scope before mutation.

## Query dependencies

For named guards declared on MappedTable row sets, read the [query guard contract](query-guards.md). It owns declaration rules, read ordering, flush replay, exceptions and caller responsibilities.

For explicit SQL expectations and manually coordinated locks, read [manual queries and guards](manual-queries.md). These mechanisms supplement row expectations; the caller is responsible for enrolling every writer that affects the invariant.

## Test ownership and maintenance

The context's suites live in `src/StoredState/Tests`, including Symfony assembly from `StateStore_Bundle`.
Each file owns a guarantee; providers express alternative mappings, observation APIs or mutation kinds.

| Guarantee | Suite |
| --- | --- |
| State representations and embedded values preserve their physical mapping; deletion needs a valid identifier but no hydratable representation | [StateMappingTest](../../src/StoredState/Tests/StateMappingTest.php) |
| State views share buffered writes and deletions, preserve original expectations and start fresh after clear | [BufferedStateViewTest](../../src/StoredState/Tests/BufferedStateViewTest.php) |
| Value, presence and absence observations protect the dependency actually read, including across deletion and shared views | [StateObservationTest](../../src/StoredState/Tests/StateObservationTest.php) |
| Collection hydration, reconciliation and owner cleanup respect identities, membership, optimistic item values and atomic rollback with immediate foreign keys | [CollectionOwnershipTest](../../src/StoredState/Tests/CollectionOwnershipTest.php) |
| Recorded queries replay before writes, compare strictly and reject mutable expected values | [QueryReplayTest](../../src/StoredState/Tests/QueryReplayTest.php) |
| Guarded decision reads reject affected pending changes before executing or queuing a query | [QueryReadOrderingTest](../../src/StoredState/Tests/QueryReadOrderingTest.php) |
| Mapped dependencies enroll object and direct writers, including collection reconciliation | [QueryDependencyTest](../../src/StoredState/Tests/QueryDependencyTest.php) |
| State views use the same physical lock identity; a rejected guard leaves the owner and its collection intact | [FlushCoordinationTest](../../src/StoredState/Tests/FlushCoordinationTest.php) |
| Cooperative guards share or exclude competing transactions and remain separate from persistence locks | [CooperativeLockingTest](../../src/StoredState/Tests/CooperativeLockingTest.php) |
| Symfony discovers root states and collection items, shares table views and assembles guards in dumped containers | [ContainerIntegrationTest](../../src/StoredState/Tests/ContainerIntegrationTest.php) |

The shared [fixture](../../src/StoredState/Tests/Support/StateStoreFixture.php) derives mappings from attributes
and opens explicit transaction boundaries; assertions stay in the suites. Memory and Postgres share owner-cleanup
and conflict cases. Postgres setup creates the needed tables in an isolated schema with immediate foreign keys;
contention cases retain two real connections. Row-plan mechanics, backend encodings and
intrinsic persistence locks belong to [MappedTable's suites](mapped-table.md#test-ownership-and-maintenance);
StateStore covers their composition with objects, collections and decision guards.

Use the shared [test-refactoring rules](../development.md#refactoring-tests) to maintain these guarantees
and compare coverage and mutations.
