# Ordered writes in Batched row sets

The [Mapped Table reference](../stored-state/mapped-table.md#batched-writes) owns the public API.
This note records why the design separates a sequence of instructions from calculations within an instruction.

## Why keep the journal

Order determines the final row. A delete followed by an insert must create a fresh row with
its own defaults. The reverse sequence can be cancelled because the strict insert could
only have succeeded on an absent key. An upsert followed by a delete still needs a delete
because the key may have existed before the upsert.

A [BatchedRowSet](../../src/StoredState/MappedTable/BatchedRowSet.php) addresses rows and keeps
the journal in flush order. Each [buffered key](../../src/StoredState/MappedTable/Buffer/BatchedRowUpdate.php)
tracks presence, merges or cancels writes and resolves reads. Reads trace dependencies back
from the requested columns. A write never fetches a row to choose an execution path.

The [sequential PostgreSQL comparison](../../src/StoredState/Tests/MappedTable/Sequential/README.md)
runs each reference instruction independently. Merging preserves successful results under
the [Batched contract](../stored-state/mapped-table.md#batched-writes).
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

The [write merger](../../src/StoredState/MappedTable/Plan/BatchedWriteMerger.php) checks
presence rules and decides which kind of statement could represent two instructions.
[BatchedAssignments](../../src/StoredState/MappedTable/Plan/BatchedAssignments.php) then
combines their column operations. It reads all inputs from the earlier instruction and
builds the new assignments separately. If a column needs an intermediate value that
cannot be reproduced, both instructions stay in the journal.

Replacing an immutable plan entry in both the journal and the per-key index leaves
earlier snapshots intact. Each key remembers its latest journal position.
The default [Batched contract](../stored-state/mapped-table.md#batched-writes) lets
compatible instructions reuse that position regardless of intervening writes to other
keys. A key with multiple unmerged writes also tracks their earlier positions so a delete
can remove those entries without scanning the journal. Positions stay stable until the row
set builds a dense snapshot. After cancellation the buffer records absence until the next
creation, flush or clear.

The first `rowsForOwner()` or `reconcileForOwner()` indexes all buffered keys by owner.
Later writes add new keys to the index. Subsequent owner operations visit only the requested
collection. Buffers used solely for direct key access never build the index.

A cleanup freezes the journal positions of the affected keys. Retained rows still need
the earlier values for reads and a later delete must remove any retained creation.
A whole-table cleanup freezes every key.

The compiler chooses a [statement grouping policy](../../src/StoredState/MappedTable/StatementGrouping.php)
separately from in-memory merging. Independent writes can share SQL across intervening keys.
Scoped batched writes with merging enabled can group consecutive writes. For ordered and
optimistic plans, schema checks decide between consecutive grouping and individual statements.

### What carries over from RocksDB

The [RocksDB merge contract](https://github.com/facebook/rocksdb/blob/main/include/rocksdb/merge_operator.h#L139-L260)
distinguishes two decisions. A partial merge can combine operands in order without seeing
the original value. It can decline when the combination would depend on that value.
A full merge applies the remaining operands to a known value or a known absence.
[RocksDB resolves these operands](https://github.com/facebook/rocksdb/wiki/Merge-Operator-Implementation)
during reads and compaction. Here the journal lasts only for the current batch, and SQL
can apply a remaining expression directly to a stored column.

For example, `mergeAfter()` combines adjacent JSONB appends in order. An intervening
removal can depend on the contents of the list and stays in order.

An `insertIfAbsent()` followed by an increment illustrates why Ultra also tracks presence.
On creation the counter starts at the supplied value or its constant integer default.
On conflict the same increment still needs the stored counter. One upsert can carry both
results. Projections that need each call to `nextval()` use `mergeWrites: false`.

### Evaluating known inputs and combining deltas

The creation branch resolves omitted inputs from the mapping as needed. A nullable
column with no explicit default supplies SQL `NULL`. An unknown SQL expression cannot
supply a value in memory. JSONB defaults containing a PHP float also stay in SQL because
rounding can change whether a list already contains a value. The conflict branch keeps
its references to the stored row.

When all inputs are known, a [column expression](../../src/StoredState/MappedTable/Plan/ColumnExpression.php)
can produce a literal. Setting a counter to ten and incrementing it ten times then binds twenty.
Across instructions, the merger evaluates all assignments against the same snapshot of the
preceding literals. If evaluation fails, the expression stays in the plan. The update may
match no row. A strict insert still checks absence even when it absorbs a later update.

With an unknown base, [Increment](../../src/StoredState/MappedTable/Increment.php) combines
deltas when their sum fits a PHP integer. For example, `+2, -5, +4, -1` becomes `+0`.
An intermediate integer overflow can disappear because the database checks only the
retained sums. The caller must ensure that [merged insert candidates](../stored-state/mapped-table.md#inserting-only-absent-rows)
satisfy SQL constraints even on conflict. Callers that need every individual range check
can [disable merging across calls](../stored-state/mapped-table.md#merging-repeated-writes).

Applications can supply a [merge rule](../stored-state/mapped-table.md#custom-column-operations)
for calculations on one column. They must preserve the result wherever the original sequence
succeeds. The row set owns presence, ordering and the decision to combine writes.

### Growing JSON documents

Even a known value can be expensive to compute repeatedly. Appending one element at
a time to an insert candidate would copy every prefix of the list. The journal avoids
those copies with immutable blocks in a [balanced tree](../../src/StoredState/MappedTable/Plan/AppendSequence.php).
Joining two sequences copies only the blocks along one edge. The logarithmic depth also
bounds the call stack when PHP releases a long sequence. `RowChanges` uses the same
structure for long descriptions and keeps short ones in a single array.

[JSON object edits](../../src/StoredState/MappedTable/Plan/JsonProperties.php) combine
small patches in the newest block and share earlier blocks. A read, a dependent edit
or a public plan snapshot can materialize the resulting JSON value. The adapters
receive ordinary column values and SQL operands.

### Grouping SQL statements

[Statement batching](../stored-state/mapped-table.md#statement-batching) then groups compatible
entries for distinct keys. The PostgreSQL adapter tracks the latest statement for each shape and
the last statement assigned to each key. A row can join a compatible statement only when that
statement comes strictly after the previous one for its key. A shared `ON CONFLICT` calculation requires matching SQL and
operand values. The candidates may still differ. Binding typed arrays per column saves
placeholders on large batches, while small upserts use `VALUES` to avoid array encoding costs.

Memory grows with the remaining plan and per-key index. The index stores a single instruction
directly and allocates a history only for additional unmerged writes to the same key. Benchmarks
should distinguish repeated keys from distinct keys and report SQL counts as well as timings.
Follow the [direct PostgreSQL benchmark setup](../development.md#direct-postgresql-benchmarks).

## PostgreSQL comparison at 8367d2e9

These historical measurements compare `d4a14454` (main) with `8367d2e9` (journal).
Both used the former `singleWriter` option. See [current concurrency responsibilities](../stored-state/mapped-table.md#concurrent-projection-writes).
Main grouped writes by SQL shape across keys. The journal grouped consecutive compatible
entries after merging. To isolate the effect of order, the three status and counter cases
changed the status of the same 50 keys and incremented the same 50 other keys.

| Work per transaction | SQL main / journal | Direct ms main / journal | Delayed ms main / journal |
| --- | ---: | ---: | ---: |
| 100 two-column upserts, half the keys present | 1 / 1 | 1.67 / 1.44 | 11.10 / 10.58 |
| 10 increments each on 10 keys, round-robin | 1 / 1 | 0.58 / 0.59 | 9.89 / 10.30 |
| 50 status updates then 50 counter updates | 2 / 2 | 1.46 / 1.23 | 15.32 / 15.01 |
| Same updates shuffled into 56 runs | 2 / 56 | 1.44 / 4.13 | 14.65 / 174.49 |
| Same updates alternating | 2 / 100 | 1.45 / 5.06 | 15.77 / 297.41 |
| Reconcile 20 owners with five rows each | 2 / 40 | 2.92 / 4.10 | 19.26 / 131.11 |
| 100 keys, each with `insertIfAbsent` then +3 | 100 / 1 | 5.50 / 1.85 | 305.16 / 14.69 |
| Same pairs with increments cycling from +1 to +5 | 100 / 100 | 5.42 / 5.52 | 294.75 / 298.96 |

The last two cases had 50 existing keys. The journal shared one conflict calculation
only when its bound increment matched. Each reconciliation replaced one member and updated four.

PHP 8.5.13 and DBAL 4.6.0 used `pdo_pgsql` against PostgreSQL 18.6 on the Docker bridge.
The table had a composite text primary key, no secondary index and no concurrent writers.
A 2 ms outbound client delay raised median `SELECT 1` time from 0.023 to 2.74 ms.
Times include buffering, flush and transaction boundaries. SQL counts come from separate
traces excluding `BEGIN` and `COMMIT`. After warmup, revisions alternated for 20 direct
and 10 delayed samples each. The table reports medians. Each sample checked all final rows.

The [projection worker](../../src/Projection/Tests/Benchmark/queue-comparison.php) showed
a smaller difference on a backlog of 512 source events with 128-event pages. Only ItemStock
used BatchedRowSet, in default mode. It accounted for one of 138 SQL statements on both
revisions. Across seven runs, median drain time excluding ingestion was 55.03 / 54.94 ms
direct and 631.05 / 643.52 ms with delay. All three read models were checked after each run.

### What singleWriter changed at 8367d2e9

A separate check updated 100 distinct existing rows in key order. Both modes issued one
statement when every map supplied `units` then `copy`. Reversing the field order on alternate
rows produced 100 statements in default mode and one in single-writer mode. Alternating
between updating only `units` and only `copy` produced 100 statements in both modes.
The [PostgreSQL adapter](../../src/StoredState/MappedTable/Storage/PostgresRowSetStorage.php)
could sort column names when comparing adjacent writes. It did not move either update
past a different shape. The [input semantics of maps and ordered edits](../stored-state/mapped-table.md#field-maps-and-ordered-changes)
were identical in both modes.

### Regrouping independent writes

A follow-up run compared `8367d2e9` with its single-writer option enabled against the
automatic grouping introduced when that option was removed. It repeated the 100-key cases
above with the same database, network profiles and transaction boundaries. Each revision
had 16 direct and eight delayed samples after warmup. These are medians from that run.

| Work per transaction | SQL before / after | Direct ms before / after | Delayed ms before / after |
| --- | ---: | ---: | ---: |
| Two-column upserts | 1 / 1 | 1.44 / 1.37 | 11.52 / 11.06 |
| Status and counter updates in 56 runs | 56 / 2 | 4.16 / 1.18 | 174.94 / 15.48 |
| Alternating status and counter updates | 100 / 2 | 5.19 / 1.28 | 302.60 / 15.35 |
| Reconcile 20 owners with five rows each | 40 / 2 | 4.04 / 2.56 | 129.05 / 18.93 |
| Insert if absent then increment by +1 to +5 | 100 / 5 | 5.51 / 2.06 | 313.38 / 24.11 |

The five different increments still require five conflict calculations. With 1,000
alternating updates the absolute assignments split at 256 rows, so the two shapes
needed three statements. These measurements used one client without write contention.
