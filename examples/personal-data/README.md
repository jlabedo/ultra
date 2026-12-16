# Personal data examples

Follow [development setup](../../docs/development.md#setup) and run from the repository root.

## Share an address between an event and a state

```sh
php examples/personal-data/decisions.php
```

[decisions.php](decisions.php) runs the compiled mediator in memory. `ChangeDestination` returns
one [record](../../docs/personal-data/README.md#return-personal-data-effects), a delivery state and
an event. `SetDoorCode` returns a record and a state only. The script checks the IDs in storage,
erases both versions of the code, reads the surviving address and verifies that a rejected
write leaves the state unchanged. The erased category stays closed for that customer.

## PostgreSQL setup

The two workloads below create and drop their own tables in a test database. Use synthetic data
because plans and traces can include personal values.

```sh
export ULTRA_TEST_POSTGRES_DSN=pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test
```

## Search a customer directory

[directory.php](directory.php) writes `Reference<Address>` and `Reference<Geography>` per move to a
PostgreSQL event store. It checks the scalar event payload on every append. The private records
use [Mapper aliases](../../docs/personal-data/README.md#map-value-objects) `address.v1` and `area.v1`.
The nested `PostalCode` validates five digits and maps to a string through `#[AsValue]`.
The [projection](../../docs/projections/README.md) applies pages of 500 events through
`ProjectionRuntime` and stores just the current reference IDs in a temporary directory.
The script drives replay directly so it can discard the projection and start over. It resolves
the current pair in one batch and checks both object types alongside the indexed searches.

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
| None | 745.2 ms | 0.463 ms | 6.259 ms |
| Street and postal code | 762.0 ms | 0.487 ms | 0.029 ms |

The common postal code matches almost the entire directory. Expect a different plan for that count.

## Replay peer reviews after erasure

Every review records the names of two people. A reviewer can be an author on another event.
The same person appears with different names over time. One erasure must remove every version
in both roles while leaving the other person's history intact.

```sh
php examples/personal-data/replay.php 10001 500 query-streams
php examples/personal-data/replay.php 10001 500 query-streams --objects
php examples/personal-data/replay.php 10001 500 hstore --objects
php examples/personal-data/replay.php 50000 1000 query-streams --objects
```

The arguments select review count, page size and journal. The script appends one page per transaction,
counts facts without resolving names, checks every historical name, erases every other subject
and checks all versions again.
Each enriched page resolves both roles in one query. Use an uneven last page to check pagination.
The default stores arrays without Mapper. `--objects` maps `ReviewName` to the same JSON shape.
The script checks the recovered type and value of every live name. Wall times include PHP checks,
SQL tracing and client transport.

These are local medians from seven runs per representation on PostgreSQL 18 with 10,001 reviews,
20,002 versions and 500 reviews per page using `query-streams`. Both versions used zero personal
data queries for facts alone and 21 per enriched replay. Timing variation between runs exceeded
the differences in medians.

| Representation | Append | Replay with names | Replay after erasure |
| --- | ---: | ---: | ---: |
| Array | 786.2 ms | 683.2 ms | 642.8 ms |
| ReviewName | 775.4 ms | 663.9 ms | 638.8 ms |

For application examples see the [Faculty decision](../faculty/src/Faculty/Write/EnrollStudentInFacultyCommand.php)
and its [projection](../faculty/src/Faculty/Read/FacultyReadModelProjection.php). Run `composer install`
and `vendor/bin/phpunit` in `examples/faculty` with a fresh test database. The tests exercise the
PostgreSQL journal and an in-memory HTTP session across kernel reboots.
See the [personal data contract](../../docs/personal-data/README.md) for guarantees and limits.
