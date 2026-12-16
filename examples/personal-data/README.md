# Personal data examples

Follow [development setup](../../docs/development.md#setup) and run from the repository root on a test
database. Both scripts create and drop their own tables. Use synthetic data because plans and traces
can include personal values.

```sh
export ULTRA_TEST_POSTGRES_DSN=pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test
```

## Search a customer directory

[directory.php](directory.php) writes two references per move to a PostgreSQL event store.
The [projection](../../docs/projections/README.md) applies pages of 500 events through
`ProjectionRuntime` and stores just the current reference IDs in a temporary directory.
The script drives replay directly so it can discard the projection and start over.

```sh
php examples/personal-data/directory.php 10001
php examples/personal-data/directory.php 10001 --scan
php examples/personal-data/directory.php 50001
```

The first customer moves from Street 1 to New Street. The script checks the following results
against the database. The other customers keep their postal code `01234` throughout.

| Step | Search for Street 1 | Search for NEW STREET | Customers in 44000 |
| --- | --- | --- | --- |
| Project both moves | None | Customer 1 | 1 |
| Erase customer 1's address category | None | None | 1 |
| Rebuild from the same journal | None | None | 1 |
| Erase the entire subject | None | None | 0 |

Compare append time and the printed `EXPLAIN (ANALYZE, BUFFERS)` for the same selective lookup.
`--scan` omits both personal field indexes. Both runs index the directory reference columns.
Check the estimated and actual rows, buffers and access paths on both sides. Execution time
excludes planning and client transport. Plans depend on data distribution and table statistics.
See [indexed search](../../docs/personal-data/README.md#search-a-postgresql-projection) for the contract.

For orientation, these are local medians from seven runs per configuration with 10,001 customers
on PostgreSQL 18. The lookup matched one row. The append includes PHP work and the journal write.

| Personal field indexes | Append 10,002 moves | SQL planning | SQL execution |
| --- | ---: | ---: | ---: |
| None | 573.2 ms | 0.344 ms | 5.586 ms |
| Street and postal code | 616.0 ms | 0.387 ms | 0.026 ms |

The common postal code matches almost the entire directory. Expect a different plan for that count.

## Replay peer reviews after erasure

Every review records the names of two people. A reviewer can be an author on another event.
The same person appears with different names over time. One erasure must remove every version
in both roles while leaving the other person's history intact.

```sh
php examples/personal-data/replay.php 10001 500 query-streams
php examples/personal-data/replay.php 10001 500 hstore
php examples/personal-data/replay.php 50000 1000 query-streams
```

The arguments select review count, page size and journal. The script appends one page per transaction,
counts facts without resolving names, checks every historical name, erases every other subject
and checks all versions again.
Each enriched page resolves both roles in one query. Use an uneven last page to check pagination.
The script reports wall times including PHP checks, SQL tracing and client transport.

For application examples see the [Faculty decision](../faculty/src/Faculty/Write/EnrollStudentInFacultyCommand.php)
and its [projection](../faculty/src/Faculty/Read/FacultyReadModelProjection.php). Run `composer install`
and `vendor/bin/phpunit` in `examples/faculty` with a fresh test database. The tests exercise the
PostgreSQL journal and an in-memory HTTP session across kernel reboots.
See the [personal data contract](../../docs/personal-data/README.md) for guarantees and limits.
