# Inspecting MappedTable SQL

Compare the buffered [row plan](../../docs/stored-state/mapped-table.md#sql-inspection)
with DBAL calls on a real PostgreSQL database. To add a case, [write a scenario](#write-a-scenario).
To instrument an existing connection factory, [install the collector](#reuse-the-collector).

## Run a scenario

Finish [repository setup](../../docs/development.md#setup), including PostgreSQL.
Run from the repository root. The last command deliberately exits with status 1
after the stale expectation triggers rollback.

```bash
export ULTRA_TEST_POSTGRES_DSN='pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test'
php examples/mapped-table-sql/bin/inspect.php batch-writes
php examples/mapped-table-sql/bin/inspect.php check-only
php examples/mapped-table-sql/bin/inspect.php optimistic-conflict
```

Alternatively, install this example independently with `composer install` in this directory, then run
`php bin/inspect.php`. Pass `--dsn` to override the environment variable. An explicit `pgsql://` URL selects
the native driver; `pdo-pgsql://` selects PDO. The collector works with both.

| Scenario | What to look for |
| --- | --- |
| [batch-writes](scenarios/batch-writes.php) | Repeated changes to `a` merge in the plan. Its absence expectation is enforced by the INSERT it shares with `b` and `c`. The statement uses `DEFAULT` for columns each row omits. |
| [check-only](scenarios/check-only.php) | A read precedes BEGIN. The scenario enables standalone absence checks, which take shared advisory locks. |
| [optimistic-conflict](scenarios/optimistic-conflict.php) | The first two updates share one statement. A stale expectation leaves the batch one row short, so the caller rolls it back and the third update never executes. |

## Read the report

The report prints the immutable plan captured after application work, before flush and clear. It lists row
keys, resolved modes, expected presence and columns, writes, expected membership, ignored keys and retained
membership. A failure during application work retains the plan prepared before that failure. A setup failure
has no plan.

The driver trace stays chronological and labels `setup`, `scenario` and `cleanup`. Each SQL entry keeps its
placeholders, bound parameter values and driver types. Transaction calls and SQL failures are included. The
scenario summary excludes setup and cleanup; its SQL execution count excludes transaction calls and failed
preparation. An optimistic conflict can follow a successful SQL call with zero affected rows: the overall
result then reports the adapter's `ConcurrencyException` separately from driver errors.

The output is plain text and can be redirected:

```bash
php examples/mapped-table-sql/bin/inspect.php check-only --no-ansi > /tmp/check-only-sql.txt
```

Exit status is 0 on success and 1 on scenario or cleanup failure. SQL durations measure the named driver call
using a monotonic clock. They exclude connection setup, successful statement preparation, fetching and PHP
hydration, and include network time and lock waits. Failed preparation is shown as `PREPARE FAILED` when
the driver detects an error at that stage. These observations are diagnostic measurements, not a benchmark
or an explanation of the PostgreSQL execution plan.

Use the [flush benchmark](../../docs/stored-state/mapped-table-postgres-benchmark.md) to compare statement
counts and throughput across revisions. To [compare pipelined flushes](../../docs/stored-state/mapped-table-postgres-benchmark.md#compare-pipelined-flushes),
use an `ultra-pgsql://` URL and pass `--pipeline` to `bin/benchmark-flush.php` for groups of up to
32 commands. Use `--pipeline-size=1` for strict validation after each command. For example,
`update-alternating --rows=1000 --pipeline-size=32 --conflict-at=33` fails on the first update
of the second group. The benchmark rolls back the transaction and verifies the original rows.
The inspector keeps sequential execution so its DBAL trace includes all statements.

## Write a scenario

Create a PHP file returning a [Scenario](src/Scenario.php). It uses the usual `MappedRowSet` methods:

```php
<?php

use MappedTableSqlExample\Scenario;
use Ultra\MappedTable\MappedRowSet;

return new Scenario(
    static function (MappedRowSet $rows): void {
        $pending = $rows->withKey('order-1');
        $row = $pending->observe(['status'])->await();
        if (null === $row) {
            throw new RuntimeException('Missing initial row.');
        }
        $pending->setColumn('status', 'paid');
    },
    initialRows: [['id' => 'order-1', 'status' => 'pending']],
);
```

Pass the file path as the argument: `php examples/mapped-table-sql/bin/inspect.php /path/to/scenario.php`.
The callback also receives the DBAL connection and generated table name as optional second and third
arguments. A `prepare` callback receives the connection and table name before initial rows are inserted.
When it adds a column, include its `ColumnDefinition` in the scenario's `extraColumns` list. The [Schema integration](../../docs/stored-state/mapped-table.md#column-types) selects codecs for recognized SQL types. Scenario files execute as ordinary PHP.

The example creates a fresh temporary table with `id TEXT PRIMARY KEY`, `status TEXT` and `note TEXT` on a
dedicated connection. Reads and decisions run before the flush transaction; success commits and failure
rolls back through `UnitOfWork`. Cleanup drops the temporary table and closes the
connection. The example addresses one row set with the default `id` key. For different keys, owner
collections or column codecs, reuse the collector below in a PHP script assembling the corresponding row set.
Pass `mapping: new RowMapping(protectAbsentKeys: true)` to `Scenario` for
[absence checks without a write](../../docs/stored-state/mapped-table.md#protecting-absent-keys),
as in [check-only](scenarios/check-only.php).

## Reuse the collector

`ultra/testing-postgres` supplies the storage-independent [SqlTrace](../../src/Testing/Postgres/SqlTrace.php)
and [SqlTraceMiddleware](../../src/Testing/Postgres/SqlTraceMiddleware.php). Install the middleware before
creating a connection:

```php
use Doctrine\DBAL\Configuration;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

$trace = new SqlTrace();
$configuration = new Configuration();
$configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
$connection = PostgresConnectionSupport::connection($dsn, $configuration);

$trace->during('scenario', function () use ($unitOfWork): void {
    $unitOfWork->run(static function (): void {
        // Read and buffer application work here.
    });
});
$entries = $trace->entries();
```

When an application already uses middlewares, append the trace middleware to its existing configuration.
Adding a middleware after connection creation does not instrument that connection. `during()` restores
the previous phase even when work throws. `entries()` returns the collected observations, and `clear()`
starts a fresh collection. The collector neither consumes results nor changes returned values or exceptions.
Parameter values in the text report use JSON representation; binary or resource values may require a custom
renderer. Callers own their transaction boundaries and connection cleanup.

## Verification

From the repository root:

```bash
bin/phpunit src/Testing/Tests/SqlTraceTest.php src/StoredState/Tests/MappedTable/SqlInspectionTest.php
bin/phpunit --group=slow src/StoredState/Tests/MappedTable/SqlInspectionTest.php
```

The [SQL trace suite](../../src/Testing/Tests/SqlTraceTest.php) exercises real results, rebound parameters,
transaction calls and driver failures with PDO and native PostgreSQL. The
[inspection suite](../../src/StoredState/Tests/MappedTable/SqlInspectionTest.php) verifies snapshots,
pre-transaction reads, check-only SQL, partial traces on failure, cleanup, reuse and CLI exit statuses.
Storage semantics remain owned by the [MappedTable guarantees](../../docs/stored-state/mapped-table.md#test-ownership-and-maintenance).
