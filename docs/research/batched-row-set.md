# Ordered writes in Batched row sets

The [Mapped Table reference](../stored-state/mapped-table.md#batched-writes) owns the public API.
This note records why the design separates a sequence of instructions from calculations within an instruction.

## Why keep the journal

Order determines the final row. A delete followed by an insert must create a fresh row with
its own defaults. The reverse sequence can be cancelled because the strict insert could
only have succeeded on an absent key. An upsert followed by a delete still needs a delete
because the key may have existed before the upsert.

A [BatchedRowSet](../../src/StoredState/MappedTable/BatchedRowSet.php) stores an ordered plan.
A separate [per-key index](../../src/StoredState/MappedTable/Buffer/BatchedRowUpdate.php) can drop
obsolete values when a deletion determines the result of a read. Reads trace dependencies back
from the requested columns. A write never fetches a row to choose an execution path.

The [sequential PostgreSQL comparison](../../src/StoredState/Tests/MappedTable/Sequential/README.md)
runs each reference instruction independently. Merging must preserve successful results.
Tests that rely on a failure in a discarded instruction disable merging across calls.
The [storage tests](../stored-state/mapped-table.md#test-ownership-and-maintenance) cover additional
guarantees such as concurrent writes, projected reads and the exact SQL statements.

## Where expressions belong

An update of two columns in PostgreSQL reads both inputs from the row before the update.
A map preserves that behavior. Ordered [RowChanges](../../src/StoredState/MappedTable/RowChanges.php)
can name the value computed by the preceding edit. Only the resulting assignments are written.
Both representations describe a single instruction.

An application can provide a [custom operation](../stored-state/mapped-table.md#custom-column-operations).
Declared operands let the buffer compute which columns to read. The operation supplies both an
in-memory calculation and a PostgreSQL expression. It has no access to the connection, the journal
or the rest of the row through the operation interface.

## Reducing SQL work

The [write merger](../../src/StoredState/MappedTable/Plan/BatchedWriteMerger.php) combines
compatible instructions before the adapter sees them. Replacing an immutable plan entry in
both the journal and the per-key index leaves earlier snapshots intact. Each key remembers its
latest journal position. Independent assignments and increments can reuse a position
until the mode changes or an intervening operation needs to see each step. Membership cleanup
always ends a run. Constraints that can inspect intermediate values disable this optimization.

When a key has multiple unmerged instructions, each position records its predecessor for
that key. A delete walks those positions backwards, removing obsolete entries without
scanning other keys. It stops at a previous delete, a membership cleanup or a creation
that can consume an unknown SQL default. Positions stay stable until the row set builds a
dense snapshot. After a cancellation the read index still records absence until flush or clear.

When all inputs are known, a [column expression](../../src/StoredState/MappedTable/Plan/ColumnExpression.php)
can produce a literal. Setting a counter to ten and incrementing it ten times then binds twenty.
Across instructions, the merger evaluates all assignments against the same snapshot of the
preceding literals. If evaluation fails, the expression stays in the plan. The update may
match no row. A strict insert still checks absence even when it absorbs a later update.

With an unknown base, [Increment](../../src/StoredState/MappedTable/Increment.php) combines
deltas when their sum fits a PHP integer. For example, `+2, -5, +4, -1` becomes `+0`.
The result matches every successful sequential execution. An intermediate integer overflow
can disappear because the database checks only the retained sums. An upsert must also keep
a valid insert candidate, even on conflict. Callers that need every individual range check
can [disable merging across calls](../stored-state/mapped-table.md#merging-repeated-writes).

Applications can supply a [merge rule](../stored-state/mapped-table.md#custom-column-operations)
for calculations on one column. They must preserve the result wherever the original sequence
succeeds. The row set owns presence, ordering and the decision to combine writes.

[Statement batching](../stored-state/mapped-table.md#statement-batching) then groups compatible
entries for distinct keys. A shared `ON CONFLICT` calculation requires matching SQL and
operand values. The candidates may still differ. Binding typed arrays per column saves
placeholders on large batches, while small upserts use `VALUES` to avoid array encoding costs.

Memory grows with the remaining plan and per-key index. The index stores a single instruction
directly and allocates a history only for additional unmerged writes to the same key. Benchmarks
should distinguish repeated keys from distinct keys and report SQL counts as well as timings.
Follow the [direct PostgreSQL benchmark setup](../development.md#direct-postgresql-benchmarks).
