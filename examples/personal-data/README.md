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

The workloads below create and drop their own tables in a test database. Use synthetic data
because plans and traces can include personal values. The journal and personal data store
share a [PostgreSQL session](../../docs/postgres/session.md#choose-a-connection). Use
`ultra-pgsql://` to exercise the native adapter. Runs with SQL tracing keep the Doctrine
adapter so middleware observes the queries.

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
php -d opcache.enable_cli=1 examples/personal-data/directory.php 10001
php -d opcache.enable_cli=1 examples/personal-data/directory.php 10001 --scan
php examples/personal-data/directory.php 50001
```

The first customer moves from Street 1 in the East zone to New Street in the West zone.
The other customers keep their postal code `01234` in East. The `current_addresses` view
uses two [left joins](../../docs/personal-data/README.md#join-personal-fields-in-postgresql)
to read the street and postal code. The example compares these fields with typed resolution
and checks that a join to `postal_zones` counts only current references.

| Step | Customer 1 in the view | Search for NEW STREET | East | West |
| --- | --- | --- | ---: | ---: |
| Project both moves | New Street, 44000 | Customer 1 | 10,000 | 1 |
| Erase customer 1's address category | NULL, 44000 | None | 10,000 | 1 |
| Rebuild from the same journal | NULL, 44000 | None | 10,000 | 1 |
| Erase the entire subject | NULL, NULL | None | 10,000 | 0 |

Compare append time and the printed `EXPLAIN (ANALYZE, BUFFERS)` for the same selective lookup.
`--scan` omits both personal field indexes. Both runs index the directory reference columns.
Check the estimated and actual rows, buffers and access paths on both sides. Execution time
excludes planning and client transport. Plans depend on data distribution and table statistics.
See [indexed search](../../docs/personal-data/README.md#search-a-postgresql-projection) for the contract.

## Erase copies in a search projection

```sh
php -d opcache.enable_cli=1 examples/personal-data/copies.php 10001
```

[copies.php](copies.php) builds a full-text search document from a recipient and a street.
The [copy rules](../../docs/personal-data/README.md#copies-and-projections) delete that document
when either value disappears. A separate parcel row keeps the tracking number and clears
only the recipient's name when the identity disappears. All reference columns have UUID indexes.

The script writes one registration per parcel. Every fifth parcel shares a customer and
the same name reference, with a different address version each time. The projection buffers
references and calls `resolveManyForCopy()` once per page of up to 500 registrations. Its
transaction covers the locked read and a bulk write to both tables. An erased value never
contributes to a new search document. The script drives replay directly so it can truncate
the two read models and rebuild them from the unchanged journal.

| Step | Matches for Ada Cedar | Copies of Ada's name in parcels | Parcel rows |
| --- | ---: | ---: | ---: |
| Build from the journal | 2,001 | 2,001 | 10,001 |
| Erase addresses | 0 | 2,001 | 10,001 |
| Replay from the start | 0 | 2,001 | 10,001 |
| Erase the customer | 0 | 0 | 10,001 |
| Replay again | 0 | 0 | 10,001 |

Local medians over seven interleaved runs after one warmup per configuration, using PHP
8.6 with CLI OPcache and PDO over Docker's published port to PostgreSQL 18.6, were
905 ms for the initial build, 36 ms for erasing 2,001 addresses and their search documents,
and 11 ms for erasing the remaining identity and clearing 2,001 names. Each build included
journal reads, typed resolution, both projection writes and index maintenance.

An isolated comparison using ordinary `resolveMany()` took 804 ms for the same build.
The ranges overlapped (817–970 ms with locks, 660–870 ms without). This measures the cost
without competing transactions. The ordinary read can race with erasure and is unsafe
for persistent copies.

## Count topics across survey submissions

```sh
php -d opcache.enable_cli=1 examples/personal-data/survey.php 10000
```

[survey.php](survey.php) records two feedback forms per respondent as nested arrays.
It writes batches of 500 respondents directly through PersonalData without Mapper, an
event journal or a field index. Each form contains contact details and two selected topics.
The whole test database belongs to the report's scope. A lateral join expands
`answers.topics` into one row per selection, then SQL groups by topic.

The script checks that erasing one respondent's feedback removes both contributions
to delivery and one each to packaging and support. This report intentionally counts
all live versions. Using this approach for current addresses would count past moves too.

## Compare document storage

These are local medians from nine interleaved runs per configuration after one warmup
each. PHP 8.6 with CLI OPcache and PDO connected to PostgreSQL 18.6 through Docker's
published port. Each run used fresh tables and one writer. The baseline used the
adapter at `c0ca4855` with `payload::json` and the corresponding JSON operators in
the same example queries. The commands above run the current `jsonb` implementation.

The directory appends 10,002 moves for 10,001 customers in batches of 500 moves.
Append includes PHP, the journal and 20,004 private values. The SQL lookup finds
one customer. The zone report covers the directory immediately after projection.

| Payload | Personal field indexes | Append | Street lookup | Zone report |
| --- | --- | ---: | ---: | ---: |
| text | None | 577.6 ms | 5.288 ms | 12.29 ms |
| jsonb | None | 581.4 ms | 3.336 ms | 7.95 ms |
| text | Street and postal code | 612.5 ms | 0.020 ms | 12.56 ms |
| jsonb | Street and postal code | 614.8 ms | 0.020 ms | 8.16 ms |

The append differences were smaller than the variation between runs. Both indexed
lookups used the personal field index and the directory's UUID index. The common postal
code matches almost the entire directory. Expect a different plan for that count.

The survey isolates the cost of 20,000 nested documents. Both the zone and topic
reports include client transport and planning. The script measures sizes outside
the timed operations before erasure. The records table size from `pg_relation_size`
includes the payloads and excludes indexes.

| Payload | Write | Topic report | Records table | Payloads only |
| --- | ---: | ---: | ---: | ---: |
| text | 268.1 ms | 32.13 ms | 5,120,000 bytes | 3,413,340 bytes |
| jsonb | 291.4 ms | 13.30 ms | 5,857,280 bytes | 4,175,480 bytes |

For these forms, `jsonb` increased write time by 8.7% and table size by 14.4%.
Counting the 40,000 topic selections took 59% less time. Results depend on document
shape, batch size, indexes and the number of fields inspected per query.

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

These measurements predate the change to `jsonb` for private documents. The event
payloads already used `jsonb`. These are local medians from seven interleaved runs per
configuration on PostgreSQL 18.6 and PHP 8.6 with CLI OPcache enabled. Each run wrote
10,001 reviews and 20,002 name versions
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
