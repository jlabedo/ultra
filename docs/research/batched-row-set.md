# Ordered writes in Batched row sets

The [Mapped Table reference](../stored-state/mapped-table.md#batched-writes) owns the public API.
This note records why the design separates a sequence of instructions from calculations within an instruction.

## Why keep the journal

Consider a row that was present before the batch. A strict insert followed by a delete fails at
the insert. Collapsing the pair into a deletion loses the unique violation. Similarly, two
opposite increments can overflow the column on the first update even when the final sum fits.
Executing the writes in order keeps the failure and lets the surrounding transaction roll back.

A [BatchedRowSet](../../src/StoredState/MappedTable/BatchedRowSet.php) stores an ordered plan.
A separate [per-key index](../../src/StoredState/MappedTable/Buffer/BatchedRowUpdate.php) can drop
obsolete values when a deletion determines the result of a read. Reads trace dependencies back
from the requested columns. A write never fetches a row to choose an execution path.

The [sequential PostgreSQL comparison](../../src/StoredState/Tests/MappedTable/Sequential/README.md)
runs each reference instruction independently and compares the complete transaction outcome.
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
latest journal position. Independent scalar assignments and increments can reuse a position
until the mode changes or an intervening operation needs to see each step. Membership cleanup
always ends a run. Constraints that can inspect intermediate values disable this optimization.

For relative increments the [range](../../src/StoredState/MappedTable/Plan/IncrementRange.php)
stores the total and the two extreme partial sums, including zero. For any starting counter,
every sum fits the column exactly when both extremes fit. For example, `+2, -5, +4, -1`
visits offsets `2, -3, 1, 0`. Visiting `-3, 2, 0` checks the same bounds and yields the
same result. A monotone run needs only its total. An upsert must also keep a valid insert
candidate at each step, even on conflict. If a necessary delta cannot be represented, the
journal keeps separate instructions.

Applications can supply a [merge rule](../stored-state/mapped-table.md#custom-column-operations)
for calculations on one column. They own the equivalence of the two evaluations, including
intermediate failures. The row set owns presence, ordering and the decision to combine writes.

[Statement batching](../stored-state/mapped-table.md#statement-batching) then groups compatible
entries for distinct keys. A shared `ON CONFLICT` calculation requires matching SQL and
operand values. The candidates may still differ. Binding typed arrays per column saves
placeholders on large batches, while small upserts use `VALUES` to avoid array encoding costs.

Memory grows with the remaining plan and per-key index. The index stores a single instruction
directly and allocates a history only for additional unmerged writes to the same key. Benchmarks
should distinguish repeated keys from distinct keys and report SQL counts as well as timings.
Follow the [direct PostgreSQL benchmark setup](../development.md#direct-postgresql-benchmarks).
