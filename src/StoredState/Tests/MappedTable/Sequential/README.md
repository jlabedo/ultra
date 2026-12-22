# Sequential PostgreSQL comparison for Batched

Run from the root with the usual [PostgreSQL test setup](../../../../../docs/development.md#postgresql-tests).

```sh
php src/StoredState/Tests/MappedTable/Sequential/compare.php
php src/StoredState/Tests/MappedTable/Sequential/compare.php --single-writer
php src/StoredState/Tests/MappedTable/Sequential/compare.php --export > var/sequential.jsonl
```

The default PHPUnit suite compares all scenarios on both backends and on the PostgreSQL
single-writer path. It also checks ordered edits on existing rows and rollback on a failed insert.
The first two commands above print one JSON record per difference and exit with status 1 when
differences remain. The flag selects the PostgreSQL single-writer path.

The export contains one independent scenario per line with a name, seed rows, ordered steps,
the candidate's `mergeWrites` setting and the expected result. Only the reference runs during
export. The step shapes are defined in
[SequentialPostgres](SequentialPostgres.php). Add deterministic cases to [Scenarios](Scenarios.php).

The reference always runs each step separately. Candidates use [write merging](../../../../../docs/stored-state/mapped-table.md#merging-repeated-writes)
by default. Some scenarios require an intermediate failure to abort the transaction. They
explicitly disable merging for transient overflows, a duplicate insert followed by a delete
and an invalid JSONB increment followed by an assignment. These cases still compare the
exact SQLSTATE and rolled-back rows. Valid insert and delete pairs, final overflows and overflows
before a condition reads the counter run with merging enabled.
[BatchedCompositionTest](../BatchedCompositionTest.php) covers merged increments and
[WriteSemanticsTest](../WriteSemanticsTest.php) covers cancellation of pending inserts.

Each step is a separate instruction. An insert or upsert includes its fields. A subsequent update
acts on the row visible at that point. A zero-row update or delete succeeds. Reconciliation deletes
unlisted keys within its scope and upserts each supplied row in order. An omitted column keeps its
value on conflict and takes its database default on creation. Each sequence uses either whole-table
or owner reconciliation. JSON object edits assume an object, and list edits assume an array or SQL null.

The reference runs SQL on a temporary table. It retains the first expected SQLSTATE, rolls back
failed sequences to their seed and reads every row. Each candidate buffers the same instructions
and flushes once. [BatchedReplay](BatchedReplay.php) translates equivalent Ultra exceptions before
comparison. PostgreSQL compares both outcomes as JSONB. The comparison covers final state and errors
for the test schema. It does not check the position of two identical errors, triggers, concurrency,
cross-table ordering, SQL traces or intermediate reads.
