# PostgreSQL pipelines for store reads and validation

Group compatible identifiers in SQL first. Use a [session pipeline](../postgres/session.md#batching-store-reads)
for the remaining independent statements on one connection. PostgreSQL executes
commands in order. Savings come from reducing the number of statements and waits
for replies. The pipeline can run in autocommit mode since `228ca798`.

## Decision and flush timings

Both variants use the [implicit pipeline](../postgres/session.md#execution) from
`main` at `82efcd41`. Revision `3cc6719e` adds asynchronous store reads, grouped
lookups per decision round and deferred validation. Times are **microseconds
per operation**. The SQL columns count submitted queries per operation.

| Operation | Main (µs) | `3cc6719e` (µs) | Change | SQL on main | SQL on `3cc6719e` |
| --- | ---: | ---: | ---: | ---: | ---: |
| 1 stored root | 45.1 | 46.9 | +3.9% | 1 | 1 |
| 2 stored roots | 90.6 | 56.8 | −37.3% | 2 | 1 |
| 4 stored roots | 179.7 | 71.8 | −60.1% | 4 | 1 |
| 8 stored roots | 354.2 | 120.3 | −66.0% | 8 | 1 |
| 1 root and 1 event stream | 247.2 | 199.4 | −19.3% | 2 | 2 |
| 2 roots and 1 event stream | 290.8 | 207.2 | −28.7% | 3 | 2 |
| 4 roots and 1 event stream | 381.9 | 218.8 | −42.7% | 5 | 2 |
| 8 roots and 1 event stream | 577.1 | 268.3 | −53.5% | 9 | 2 |
| 8 check-only tables | 368.4 | 204.8 | −44.4% | 8 | 8 |

The single-root round cost an extra 1.8 µs. Every other case improved in all
six pairs of runs. A mixed round with eight roots went from nine sequential
queries to two outstanding queries, one for the journal and one for the roots.
The flush still sent eight queries. All eight were outstanding together.

### Effect of the pipeline size

A separate comparison used the same revision (`3cc6719e`) and SQL with two session
settings. With `pipelineSize: 1` the driver validates each command before
accepting the next one. With the previous default of 64, independent queries can overlap
the wait for replies.

| Operation | Size 1 (µs) | Size 64 (µs) | Change |
| --- | ---: | ---: | ---: |
| 8 stored roots | 120.1 | 121.8 | +1.4% |
| 1 root and 1 event stream | 236.0 | 203.3 | −13.8% |
| 2 roots and 1 event stream | 249.0 | 206.5 | −17.1% |
| 4 roots and 1 event stream | 265.2 | 219.1 | −17.4% |
| 8 roots and 1 event stream | 310.2 | 268.0 | −13.6% |
| 8 check-only tables | 345.7 | 208.2 | −39.8% |

Grouping compatible roots into one SQL statement accounts for most of the
stored-only improvement. The eight-root query ran once at either size and
its timings overlapped across runs. Mixed rounds and validation benefited
from the larger pipeline in all six pairs.

### Direct store reads

These measurements bypass decisions. Each operation reads eight distinct keys or
streams on `3cc6719e`. The first strategy awaits each read immediately.
The second submits all eight before awaiting them in order. The third uses one
`getMany()` or `loadMany()` query.

| API | Eight sequential (µs) | Eight pipelined (µs) | One grouped query (µs) |
| --- | ---: | ---: | ---: |
| Mapped Table | 323.5 | 181.8 | 59.5 |
| State Store | 335.0 | 188.2 | 67.0 |
| Event Store | 1,415.2 | 1,207.6 | 516.1 |

For a single direct read, `82efcd41` and `3cc6719e` measured 39.9 and 40.6 µs
for Mapped Table, 41.2 and 42.4 µs for State Store, and 180.0 and 178.6 µs
for Event Store. The ranges overlapped for all three. For eight reads, prefer
the grouped API when the keys or stream requests are known together. Mapped
Table and Event Store already had grouped reads on main, at 60.1 and 515.7 µs
respectively.

### Measurement setup

The client ran on the [direct Docker network](../development.md#direct-postgresql-benchmarks)
with PHP 8.5.13 CLI, OPcache enabled, Xdebug off, Ultra's native driver and
PostgreSQL 18.6. Each process used one session with warm, analyzed temporary
tables and no competing writers. Each comparison alternated six pairs of runs
(AB, BA repeated three times). After five warmups per case, each run took the
median of 11 means of 40 operations each, or 12 operations for the eight-stream
direct reads. The tables report the median of the six run medians. Percentages
use unrounded times. A separate session decorator counted submissions and
outstanding results outside timed runs.

- Load one [decision round](../message-handling/decisions.md#dependent-states)
  in autocommit mode. Use distinct existing IDs in one 10,000-row table with an
  integer key and one optimistic integer column. Include identifier resolution,
  hydration, expectations and clearing the row set. Verify values in input order.
- For mixed rounds add a QueryStreams journal on the same connection with 10,000
  indexed streams of one event each. Check the replay count and the single append
  condition. Exclude compilation, dispatch, handler execution and writes.
- For validation, flush eight prebuilt row-set plans inside an open transaction.
  Each plan checks a known column value on one row of a different 10,000-row
  table. Exclude planning time, writes and transaction control. Verify that
  changing the last checked row causes a conflict before rollback.
- For direct reads reuse the same data. Verify the selected numbers and journal
  sequences in request order. Each stream fits in one page.

These timings cover warm reads and uncontended checks. They do not measure
whole-message latency, long replays, contention or throughput under load.

## Deferred decision observations

On `3cc6719e`, decisions load each group and normalize each hydrated state again
to register optimistic expectations. The revised path captures the storage values
and membership during the read. It registers them as each handler argument passes
validation, in parameter order. A required miss leaves the missing row and later
arguments unobserved. The probe checked the returned values, expected columns,
row presence and absence of writes. A separate required miss left no pending work.

| Decision round | `3cc6719e` (µs) | Deferred (µs) | Change |
| --- | ---: | ---: | ---: |
| 1 stored root | 46.1 | 44.7 | −3.0% |
| 2 stored roots | 56.8 | 52.8 | −7.1% |
| 4 stored roots | 72.1 | 63.5 | −11.9% |
| 8 stored roots | 117.9 | 83.1 | −29.5% |
| 32 stored roots | 251.6 | 211.1 | −16.1% |
| 1 root and 1 event stream | 199.4 | 197.0 | −1.2% |
| 2 roots and 1 event stream | 208.0 | 201.1 | −3.3% |
| 4 roots and 1 event stream | 220.9 | 207.1 | −6.2% |
| 8 roots and 1 event stream | 262.3 | 223.0 | −15.0% |
| 32 roots and 1 event stream | 368.6 | 322.6 | −12.5% |

This comparison used the [same setup](#measurement-setup) with consecutive IDs
starting at 1. Both versions submitted one root query and, for mixed rounds,
one journal query. Neither reached the session limit of 64 or 32. The eight-root
round improved in all six pairs, with and without the journal. For one root the
ranges overlapped.

## Choosing a native pipeline limit

The native session now defaults to 32. A separate sweep on `3cc6719e` varied the
limit on the same Docker network. Each column shows microseconds per operation.

| Operation | 1 | 4 | 8 | 16 | 32 | 64 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 root and 1 event stream | 239.0 | 205.4 | 200.6 | 201.7 | 202.1 | 202.6 |
| 64 independent state reads | 2,014.9 | 1,170.0 | 1,008.5 | 1,022.9 | 1,115.3 | 1,262.7 |
| 32 check-only tables | 1,388.5 | 904.6 | 805.3 | 720.5 | 679.8 | 680.6 |
| 64 check-only tables | 2,787.1 | 1,842.2 | 1,648.4 | 1,436.4 | 1,358.5 | 1,290.3 |
| First of 64 checks stale | 47.0 | 121.1 | 200.1 | 345.3 | 648.8 | 1,262.2 |

At size 32 a conflict on the first row sent 32 checks and surfaced about twice
as fast as at size 64. A successful flush of 64 checks cost about 5% more.
Small rounds were similar once both statements fit. Measure larger limits for
long, uncontended batches and smaller limits for frequent conflicts.

Each limit ran six times in balanced order with five warmups and 11 timed
samples per run. Each sample averaged 40 mixed rounds, eight flushes of 32
checks, or four operations for the 64-command cases. Independent reads issued
one `load()` per key before awaiting. Each validation checked a different
1,024-row table in one transaction. Conflict timing stopped at the exception
and excluded transaction control. A separate trace verified the number of
submitted queries and the first conflicting key.

## Where to synchronize

- [Stored roots](../stored-state/README.md#reads-and-observations) of one class
  and normalized scope share a lookup. Load collections after resolving the
  visible owners. Each collection needs at most one query per group of 256 owners,
  subject to the parameter limit. The limit bounds owner count, not child row volume.
- [Event histories](../event-sourcing/states.md#replay-across-pages) use
  `StreamQuery::anyOf()` within a round. A page limit applies to the union.
  Stopping at 1,000 persisted matches previously lost later matches and pending
  events and could produce a stale append condition without a competing writer.
  Continue from the returned checkpoint, apply each loader's own filter and keep
  the final condition. For independent cursors use
  [loadMany](../event-sourcing/event-store.md#eventstore-interface).
- A mixed round submits the first page and root lookups before waiting. Finish
  hydration and replay before computing dependent identifiers. The
  [integration test](../../src/MessageHandling/Tests/Stateful/StateInjectionTest.php)
  checks two SQL statements in one pipeline for a journal and two stored roots.
- [Mapped table checks](../stored-state/mapped-table.md#pipelined-flushes)
  can share a pipeline group across tables. Finish validation before the first
  write. Similarly, finish [append checks](../../src/EventSourcing/Postgres/AppendConditionCheck.php)
  before inserting events. Later checks can acquire locks even when an earlier
  check will report a conflict. Measure contention separately for busy workloads.
