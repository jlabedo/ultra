# Query guards

Query guards protect decisions based on queries over mapped rows. Readers request shared guards. Affected
writers request exclusive guards for the same name and value. Queries run once during the decision and
are replayed under the guards inside the flush transaction.

Choose a guard value shared by every writer that can change the result.
For a worked example, follow the [tenant guard](../../examples/iam/README.md)
or [booking rules](../../examples/coworking/README.md). For explicit row locks, use
[manual guards](manual-queries.md).

## MappedTable query guards

A dependency identifies a row set by its Schema table ID, the physical column that supplies the guard value and the
physical columns read by the query. The [mapped table adapter](mapped-table.md#adapter-contract) handles
guard locks on the same resource as row writes.

### Symfony attribute

Declare and inject a guard on a constructor parameter of an autowired service.

```php
use Ultra\MappedTable\Attribute\DefineQueryGuard;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDependency;

public function __construct(
    #[DefineQueryGuard('company_usage', [
        new QueryGuardDependency(BookingSchema::BOOKINGS, 'company_id', ['charged', 'start_at', 'end_at']),
    ])]
    private QueryGuard $companyUsage,
) {}
```

The guard is compiled for every coordinated writer even if the service is never instantiated.
Declare each name once. Other consumers can inject the registered service with
`#[Autowire(service: QueryGuard::class . '.company_usage')]`. A container that assembles writers must
register the guard declaration, either on an autowired service or in the extension configuration.

### Programmatic declaration

```php
use Ultra\MappedTable\QueryGuardDefinition;
use Ultra\MappedTable\QueryGuardDependency;

$guardDefinitions = [
    new QueryGuardDefinition('company_usage', [
        new QueryGuardDependency(BookingSchema::BOOKINGS, 'company_id', ['charged', 'start_at', 'end_at']),
        new QueryGuardDependency(BookingSchema::LINES, 'company_id'),
    ]),
];
```

Pass these declarations to `MappedTableExtension` in Symfony. In manual assembly, pass them as
`queryGuards` to `MappedTableUnitOfWork`, then call `queryGuard('company_usage')`.

### Dependencies and flush

Symfony validates guard names, row set definitions and columns during compilation.
It emits dependency indexes by guard name and row set, watched column sets and ordered lock namespaces.
Each guard value comes from one non-null integer or string column. An omitted column list watches the full
row and an empty list watches membership and changes to the guard value. Inserting, deleting or replacing
a row always participates. A move acquires both the old and new guard values. An affected write on a
non-key value column needs an explicit previous-value expectation for an existing row. A blind upsert with
such a value is rejected. An explicit insert must supply the value.

When a value column supports keys, readers and writers use its canonical key for pending changes and locks.
For example, upper- and lowercase spellings of a UUID share one guard, including when the column is a scope.
For other columns the guard uses the string form of the value. Choose dependencies with compatible key
semantics. If they produce different keys for a supplied value, `lock()` and `observe()` reject it before
the query runs. External writers must use the same canonical spelling.

A relative increment participates when its column is watched. When it changes the guard value,
the previous-value expectation also determines the new guard value. An observation of the
[incremented column](mapped-table.md#incrementing-integer-columns) can supply the previous value.

A [conditional assignment](mapped-table.md#conditional-column-writes) participates when its target
column is watched. When it assigns the guard value, the plan needs expectations on the stored inputs
that determine the resulting value, in addition to the previous guard value. An observation can supply
the expected inputs of its evaluated branch.

Reconciliation, including a request to retain zero items, participates even when it has zero row mutations.
The owner key must provide the guard value for every dependency affected by that reconciliation. A column
outside the owner key is usable for direct row writes. A guarded row set rejects whole-table reconciliation
because the plan cannot identify all guard values it would change.
An observation of membership alone does not request a writer guard.

### Observe before buffering writes

Call `$guard->observe($value, $query)` before preparing writes affecting that value. It rejects conflicting
pending changes before invoking the callback, including changes from direct writes against the shared
row set. `lock($value)` requests a shared guard without reading or recording a query. Callbacks must read
storage on the flush connection and return repeatable scalars, null or arrays of these values. The coordinator
compares replay results with `===`. It acquires all guards before replay, consolidating shared and exclusive
requests for the same name and value to one exclusive lock. It then delegates persistence checks and writes
to the shared mapped table adapter. PostgreSQL uses transaction-scoped advisory locks. Named guards are acquired in
name/value order, followed by manual row locks in table/key order. Use `READ COMMITTED` for replay to see
commits that precede lock acquisition.

PostgreSQL acquires up to 1,000 cooperative lock requests per statement in that order. Query callbacks
replay after the lock statements finish. See the [flush benchmark](mapped-table-postgres-benchmark.md).

Direct SQL, independently flushed row sets and other external writers need to follow the same protocol for
the invariant to hold. Acquisition is cooperative. The database remains responsible for its constraints.
The coordinator consumes the guards and query expectations on successful flush. The unit of work clears pending
work after rollback or when the decision itself fails.

## StateStore writes and errors

StateStore writes to the coordinated row sets used by MappedTable guards. A query that depends on a collection
declares the child row set and its owner column explicitly. If it also reads the parent row, add that
dependency. StateStore observations protect the row values and membership that the object view reads.

- `UnknownQueryGuardException` identifies a guard name missing from the coordinator.
- `PendingQueryChangesException` reports the guard, value, row set and key when an initial query would
  ignore an affected local mutation.
- `ConcurrencyException` reports a result that changed when the query replayed.

## Tests

[ContainerIntegrationTest](../../src/StoredState/Tests/ContainerIntegrationTest.php) covers attribute
compilation, injected guards and shared writers. [QueryGuardTest](../../src/StoredState/Tests/MappedTable/QueryGuardTest.php)
covers plan inspection, lock ordering and replay. [CooperativeLockingTest](../../src/StoredState/Tests/CooperativeLockingTest.php)
exercises contention on real PostgreSQL connections. [QueryDependencyTest](../../src/StoredState/Tests/QueryDependencyTest.php)
covers writes and reconciliation prepared through StateStore.
