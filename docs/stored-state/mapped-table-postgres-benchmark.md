# Mapped Table PostgreSQL flush benchmark

## Run

From the repository root, install the Composer dependencies and start the
[development database](../development.md#setup). The benchmark creates a temporary table on each connection.

```bash
export ULTRA_TEST_POSTGRES_DSN='pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
benchmark=examples/mapped-table-sql/bin/benchmark-flush.php
php "$benchmark" --rows=1,10,100,1000 --samples=21
```

Select individual workloads by passing their names, for example `php "$benchmark" update delete --rows=100,1000`.
To repeat the before-and-after comparison, copy the same [driver script](../../examples/mapped-table-sql/bin/benchmark-flush.php)
to the baseline revision and run it against the same database with the same settings.

```bash
git worktree add --detach /tmp/ultra-flush-before 7ec9fb7
cp "$benchmark" "/tmp/ultra-flush-before/$benchmark"
cp composer.lock /tmp/ultra-flush-before/
(cd /tmp/ultra-flush-before && composer install && php "$benchmark" update update-alternating delete checks insert --rows=10,100,1000 --samples=21)
php "$benchmark" update update-alternating delete checks insert --rows=10,100,1000 --samples=21
```

## What is measured

The timer covers `MappedTableUnitOfWork::flush()` inside an open transaction, including plan construction,
SQL execution and fetching results. Fixture setup, mapping compilation, buffering and transaction boundaries
are outside the timed interval. Each sample rolls back to the same committed data. Throughput divides the
workload size by the median duration of 21 samples after five warm-ups. A separate traced sample
counts SQL executions through the DBAL driver. This count excludes transaction calls and may differ from the
number of network round trips for a particular driver.

The workloads use a text primary key and two text columns with absence observations enabled. `update`
changes one column with an expectation on its old value. `delete` checks the same expectation before
deletion. `update-alternating` changes a different column on every other key in flush order. `checks`
alternates present and absent observations in equal proportions for even sizes. `insert` uses a single column
shape that PostgreSQL already groups.

## Results

Baseline `7ec9fb7` compared with the batched flush on PostgreSQL 18.6, PHP 8.5.11 and DBAL 4.6.0 with
`pdo_pgsql`, on an AMD EPYC 7763 VM. One client connects over loopback and writes to temporary tables.

| Workload | Rows | SQL executions before → after | Median ms before → after |
| --- | ---: | ---: | ---: |
| Conditional update | 10 | 10 → 1 | 2.037 → 0.563 |
| Conditional update | 100 | 100 → 1 | 20.524 → 2.019 |
| Conditional update | 1,000 | 1,000 → 4 | 206.660 → 17.970 |
| Conditional delete | 10 | 10 → 1 | 1.847 → 0.359 |
| Conditional delete | 100 | 100 → 1 | 18.189 → 1.328 |
| Conditional delete | 1,000 | 1,000 → 4 | 175.397 → 13.783 |
| Alternating update columns | 1,000 | 1,000 → 1,000 | 206.429 → 198.067 |
| Mixed check-only rows | 1,000 | 3 → 3 | 13.707 → 13.759 |
| Already grouped inserts | 1,000 | 2 → 2 | 14.562 → 15.409 |

At 1,000 rows, update throughput rose from 4,839 to 55,648 rows/s (11.5×) and delete throughput rose from
5,701 to 72,552 rows/s (12.7×). Updates follow the sorted row plan, so a change of column shape starts a
new statement. The alternating workload illustrates this limit. At this size the three controls kept the
same SQL counts and their medians varied by up to 6% between runs.

## Mixed deletes, owner reconciliation and guard locks

Use the same comparison procedure with baseline `03f0fe1` and workloads `delete-mixed`, `reconcile-owners`
and `guard-locks`.

```bash
php "$benchmark" delete-mixed reconcile-owners guard-locks --rows=10,100,1000 --samples=21
```

- `delete-mixed` alternates a status expectation, a nullable note expectation and a presence-only delete
  in flush order. The size is the number of row deletes.
- `reconcile-owners` starts with two rows per owner, empties half the owners and keeps one row for each of
  the others. The size is the number of owners. The SQL count includes the upsert phase.
- `guard-locks` requests one manual row lock per key in a single flush. The size is the number of locks.

PostgreSQL 18.6, PHP 8.5.11 and DBAL 4.6.0 with `pdo_pgsql`, using one client over loopback.

| Workload | Size | SQL executions before → after | Median ms before → after |
| --- | ---: | ---: | ---: |
| Mixed deletes | 10 | 10 → 1 | 1.680 → 0.244 |
| Mixed deletes | 100 | 100 → 1 | 17.494 → 1.459 |
| Mixed deletes | 1,000 | 1,000 → 4 | 168.590 → 18.030 |
| Owner reconciliation | 10 | 11 → 2 | 1.462 → 0.472 |
| Owner reconciliation | 100 | 101 → 2 | 14.985 → 2.507 |
| Owner reconciliation | 1,000 | 1,001 → 5 | 184.630 → 33.639 |
| Guard locks | 10 | 10 → 1 | 1.144 → 0.290 |
| Guard locks | 100 | 100 → 1 | 7.827 → 0.668 |
| Guard locks | 1,000 | 1,000 → 1 | 115.580 → 4.848 |

At size 1,000, throughput rose from 5,932 to 55,462 deletes/s (9.4×), from 5,416 to 29,727 owners/s
(5.5×) and from 8,652 to 206,286 locks/s (23.8×). The reconciliation count includes one upsert in both runs,
so the cleanup phase alone went from 1,000 statements to four.

## Owner membership checks and mixed inserts

Use the same comparison procedure with baseline `67a008a` and the workloads below. The `insert` workload
serves as a same-shape control.

```bash
php "$benchmark" owner-memberships insert-alternating insert --rows=10,100,1000 --samples=21
```

- `owner-memberships` registers an expectation of two existing keys per owner. The timed flush only checks
  membership. The size is the number of owners, and the count includes both advisory locking and reads.
- `insert-alternating` supplies `status` on alternate keys and `note` on the others. The size is the number
  of new rows, and the count includes the advisory lock statement for absence protection.

PostgreSQL 18.6, PHP 8.5.11 and DBAL 4.6.0 with `pdo_pgsql`, using one client over loopback.

| Workload | Size | SQL executions before → after | Median ms before → after |
| --- | ---: | ---: | ---: |
| Owner membership checks | 10 | 20 → 2 | 3.374 → 0.497 |
| Owner membership checks | 100 | 200 → 2 | 35.106 → 1.646 |
| Owner membership checks | 1,000 | 2,000 → 8 | 350.830 → 14.882 |
| Alternating insert columns | 10 | 11 → 2 | 1.565 → 0.472 |
| Alternating insert columns | 100 | 101 → 2 | 14.621 → 1.596 |
| Alternating insert columns | 1,000 | 1,001 → 5 | 137.883 → 12.645 |
| Already grouped inserts | 1,000 | 2 → 2 | 10.442 → 11.857 |

At size 1,000, throughput rose from 2,850 to 67,194 owners/s (23.6×) and from 7,253 to 79,084 mixed
inserts/s (10.9×). Each membership batch uses two statements, one for locks and one for the key read.
Mixed inserts use four insert statements and one advisory lock statement.

In two repeat runs per revision with 51 samples each, the same-shape control stayed at two SQL executions.
Its 1,000-row medians were 11.167–11.205 ms before and 11.014–11.847 ms after.

## Ordered row locks

Use the same comparison procedure with baseline `cd8ebb5`. At these sizes the ordered lock selection adds
one SQL statement per table with existing write targets or reconciliation. Read-only checks lock rows in key
order in the existing statement. The `insert-alternating` and `guard-locks` workloads exercise their original SQL paths.

```bash
php "$benchmark" update update-alternating delete-mixed reconcile-owners checks insert-alternating guard-locks --rows=10,100,1000 --samples=21
```

PostgreSQL 18.6, PHP 8.5.11 and DBAL 4.6.0 with `pdo_pgsql`, using one client over loopback. Medians
at workload size 1,000.

| Workload | SQL executions before → after | Median ms before → after |
| --- | ---: | ---: |
| Conditional update | 4 → 5 | 21.134 → 24.065 |
| Alternating update columns | 1,000 → 1,001 | 207.747 → 208.556 |
| Mixed deletes | 4 → 5 | 23.282 → 27.875 |
| Owner reconciliation | 5 → 6 | 43.722 → 51.837 |
| Mixed check-only rows | 3 → 3 | 13.324 → 11.865 |
| Alternating insert columns | 5 → 5 | 19.074 → 15.610 |
| Manual guard locks | 1 → 1 | 5.360 → 11.352 |

A reverse-order repeat with 31 samples gave 43.610 → 47.579 ms for owner reconciliation and
5.746 → 5.125 ms for the manual-lock control. Both runs measured one extra SQL execution for
reconciliation and one total SQL execution for manual locks.
