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
`ProjectionRuntime` and stores the current reference IDs in native PostgreSQL `uuid` columns.
The projection casts each incoming JSON string once on write. Lookups join UUIDs directly.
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

These are local medians from seven runs per configuration with 10,001 customers on PostgreSQL
18.6 and PHP 8.6 with CLI OPcache enabled. The lookup matched one row. The append includes PHP
work and the journal write.

| Personal field indexes | Append 10,002 moves | SQL planning | SQL execution |
| --- | ---: | ---: | ---: |
| None | 562.1 ms | 0.345 ms | 5.548 ms |
| Street and postal code | 601.2 ms | 0.421 ms | 0.021 ms |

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

## Compare reference formats

[replay.php](replay.php) writes [canonical UUIDv7 strings](../../docs/personal-data/README.md#reference-ids)
by default. The experimental `--base64url` flag encodes each UUID in 22 unpadded characters
when building a low-level event. Replay decodes each string before resolving the reference.
This keeps the experiment local to the journal. Both runs use native PostgreSQL `uuid` keys.

```sh
php -d opcache.enable_cli=1 examples/personal-data/replay.php 10001 500 query-streams --objects
php -d opcache.enable_cli=1 examples/personal-data/replay.php 10001 500 query-streams --objects --base64url
```

These are local medians from seven interleaved runs per configuration on PostgreSQL 18.6
and PHP 8.6 with CLI OPcache enabled. Each run wrote 10,001 reviews and 20,002 name versions
in pages of 500 reviews. Every run used zero personal data queries for facts alone and 21
per enriched replay, including after erasure. Timing variation exceeded the differences in medians.

| Private value | Event references | Append | Replay with names | Replay after erasure |
| --- | --- | ---: | ---: | ---: |
| Array | UUIDv7 | 734.3 ms | 664.5 ms | 652.6 ms |
| ReviewName | UUIDv7 | 753.9 ms | 671.0 ms | 646.0 ms |
| ReviewName | Base64url | 773.0 ms | 664.4 ms | 648.3 ms |

| Event references | JSONB payloads | Event table excluding indexes | Personal data primary index |
| --- | ---: | ---: | ---: |
| UUIDv7 | 1,150,115 bytes | 2,416,640 bytes | 647,168 bytes |
| Base64url | 870,087 bytes | 2,154,496 bytes | 647,168 bytes |

Each payload contains just two references. Saving 14 bytes per reference reduced the payloads
by 24% and the event table by 11%. A run with 50,000 reviews saved 1,400,000 payload bytes.
The percentage depends on other fields in the payload and how rows fit into database pages.
The script measures sizes outside the timed operations.

To isolate the effect of key order, a separate local comparison used the same append loop
with 50,000 reviews, one writer and fresh tables. Across six runs per variant, the median
primary index size for 100,000 private records was 3.18 MB with UUIDv7 and 4.03 MB with
UUIDv4, both in native `uuid` columns. The previous random text keys used 7.61 MB.
Median append times were 3.90 s, 3.82 s and 4.08 s respectively. The smaller UUIDv7 index
did not translate into a measurable speedup over UUIDv4 in this workload.

## Faculty application

For application examples see the [Faculty decision](../faculty/src/Faculty/Write/EnrollStudentInFacultyCommand.php)
and its [projection](../faculty/src/Faculty/Read/FacultyReadModelProjection.php). Run `composer install`
and `vendor/bin/phpunit` in `examples/faculty` with a fresh test database. The tests exercise the
PostgreSQL journal and an in-memory HTTP session across kernel reboots.
See the [personal data contract](../../docs/personal-data/README.md) for guarantees and limits.
