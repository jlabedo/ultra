# Mapped Table PostgreSQL flush benchmark

Use this benchmark to isolate [flush cost](#what-is-measured). To measure an entire
decision through transaction completion, use the [rewrite protocol](../research/mapped-table-rewrite/performance.md).
For individual SQL statements and failures, [trace a scenario](../../examples/mapped-table-sql/README.md).

## Run

From the repository root, install the Composer dependencies and start the
[development database](../development.md#setup). The benchmark creates a temporary table on each connection.

For performance comparisons on Docker Desktop, run the PHP commands on the
[direct PostgreSQL network](../development.md#direct-postgresql-benchmarks)
with the container DSN from that guide. The host command below uses the
published port for a local smoke test.

```bash
export ULTRA_TEST_POSTGRES_DSN='pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
benchmark=examples/mapped-table-sql/bin/benchmark-flush.php
php "$benchmark" --rows=1,10,100,1000 --samples=21
```

Select individual workloads by passing their names, for example `php "$benchmark" update delete --rows=100,1000`.

### Compare pipelined flushes

Use the same Ultra DBAL connection settings for all runs. Pass `--pipeline` for the
[default pipeline](mapped-table.md#pipelined-flushes) of up to 64 SQL commands.
`--pipeline-size=N` also enables pipelining and selects a positive limit. At size 1, PHP
checks each command before sending another. All pipeline sizes reuse prepared statements
within a flush. The timer includes statement preparation and PHP validation.
The SQL column comes from a separate sequential flush because native groups bypass the
DBAL trace. On conflict it counts only the sequential prefix through the failing command.

```bash
export ULTRA_TEST_POSTGRES_DSN='ultra-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
benchmark=examples/mapped-table-sql/bin/benchmark-flush.php
php "$benchmark" update-optional update-alternating owner-memberships --rows=100,1000
php "$benchmark" update-optional update-alternating owner-memberships --rows=100,1000 --pipeline
for n in 1 32 64 128 256 1000; do
    php "$benchmark" update-alternating --rows=1000 --pipeline-size="$n"
    php "$benchmark" update-alternating --rows=1000 --pipeline-size="$n" --conflict-at=1
done
```

Both alternating update workloads change columns on each row to prevent SQL grouping.
`update-optional` uses `updateIfPresent()`. `update-alternating` requires a matching status
on every row. The benchmark checks the updated values outside the timer. In
`owner-memberships`, a lock and its dependent read can travel together.

Use `--conflict-at` with `update-alternating` alone to expect a stale status at one position
in the sorted row plan, counting from 1. The timer ends when the exception reaches the caller.
Outside the timer, the benchmark checks the failed key, clears the buffers, rolls back the
transaction and verifies that every row has its original values. Failed flushes report latency only.

#### Ultra DBAL adapters

On the direct Docker network, the benchmark used PostgreSQL 18.6, PHP 8.5.13 and the
Ultra driver for Doctrine DBAL 4.6.0. Each cell reports the median of three run medians
in milliseconds, each with 21 samples after five warm-ups. Each workload used 1,000 rows.
The native adapter borrowed the same type of Doctrine session used for sequential execution.
All pipelined variants used groups of 64.

| Execution | Optional updates | Conditional updates | Owner memberships |
| --- | ---: | ---: | ---: |
| Ultra DBAL through Doctrine, sequential | 44.912 | 47.660 | 8.479 |
| Mapped Table pipeline before Ultra DBAL (`7e2e1d6b`) | 16.308 | 15.946 | 8.352 |
| Native futures prototype (`f1c2cd63`) | 12.401 | 13.599 | 7.951 |
| Ultra DBAL through the native adapter | 13.389 | 13.992 | 7.771 |

The first two workloads issued 1,000 SQL commands each. The membership workload already
grouped its work into eight commands. On this host the new native adapter took about a third
of the sequential time for the updates. Its conditional update medians ranged from 13.035
to 14.328 ms, overlapping the prototype's 13.272 to 14.208 ms. In a separate run with a
conflict on the first update, groups of 1 and 64 took 1.688 and 2.481 ms respectively.

#### Pipeline size and conflict position

Before the Ultra DBAL migration, one direct Docker run used PostgreSQL 18.6, PHP 8.5.13 and DBAL 4.6.0 with the Ultra driver.
Each cell is the median in milliseconds of 21 flushes after five warm-ups, with 1,000
alternating conditional updates on a temporary table. The positions identify the stale row.

| Mode | Success | Conflict at 1 | Conflict at 501 | Conflict at 1,000 |
| --- | ---: | ---: | ---: | ---: |
| Sequential DBAL | 46.378 | 1.243 | 23.847 | 47.017 |
| Pipeline 1 | 35.329 | 1.246 | 18.799 | 35.923 |
| Pipeline 32 | 16.637 | 1.794 | 9.080 | 16.281 |
| Pipeline 64 | 15.462 | 2.189 | 8.616 | 15.660 |
| Pipeline 128 | 15.070 | 3.062 | 8.275 | 14.845 |
| Pipeline 256 | 14.736 | 4.575 | 8.109 | 14.727 |
| Pipeline 1,000 | 14.299 | 13.836 | 13.812 | 13.861 |

Groups of 64 captured most of the benefit on this network while bounding the extra work
after an early mismatch. Results depend on latency and SQL shape. In a separate run on the
same setup, 1,000 homogeneous updates already occupied just four SQL statements and took
9.131 ms sequentially and 8.483 ms with groups of 64. One update took 0.045 ms and 0.043 ms
respectively.

### Compare revisions

Run the [driver script](../../examples/mapped-table-sql/bin/benchmark-flush.php) against the same database
with the same settings in both revisions. The historical baselines below predate `RowMapping`.
Use the driver from `cd8ebb5f` for those baselines to keep absence protection enabled through their adapter API.

```bash
git worktree add --detach /tmp/ultra-flush-before 7ec9fb7
git show "cd8ebb5f:$benchmark" > "/tmp/ultra-flush-before/$benchmark"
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

The single-key workloads use a text primary key and two text columns with
[`protectAbsentKeys: true`](mapped-table.md#protecting-absent-keys). `update`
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
