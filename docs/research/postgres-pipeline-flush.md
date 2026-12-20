# Flush, Sync and network delay in a PostgreSQL pipeline

Sending Flush after every Execute made two 1,000-command Mapped Table workloads 28–31% slower.
A single Flush after the first query delivered its result early even when query two was slow.
These measurements support testing selective Flush for latency-sensitive reads. They give no
reason to add Flush to every write. At the reference revision `228ca798`, the first await
synchronized a whole group. The [PostgreSQL driver](../postgres/session.md#execution) now keeps this
behavior in transactions and uses one Sync per command in autocommit.

## First result and total time

The [protocol benchmark](../../src/Postgres/Tests/Benchmark/pipeline-flush.php) uses the native
driver's parameter encoder and socket transport. The four modes below send the same anonymous commands
and one final Sync before blocking for replies. Each command returns one text value. Timings
start before the first send. The benchmark checks the ordered DataRow payloads, command count
and idle ReadyForQuery state. It compares all row payloads outside the timer.

- `group` waits for ReadyForQuery before making the first result available.
- `progressive` records the first CommandComplete without requesting Flush.
- `flush-first` and `flush-all` also record the first CommandComplete. They append Flush
  to the first or every Execute in the same client write.

Each cell shows **first result / total** in milliseconds, using the median of three run medians.
Total includes the client pause when present. The protocol experiment excludes DBAL future
resolution, PHP value decoding and callback dispatch. It measures the opportunity to consume
an early result on a successful batch. It does not test recovery or change error ordering.

| Workload | Group | Progressive | Flush first | Flush all |
| --- | ---: | ---: | ---: | ---: |
| 2 × 8 bytes | 0.037 / 0.037 | 0.036 / 0.038 | 0.030 / 0.046 | 0.030 / 0.045 |
| 64 × 8 bytes | 0.327 / 0.327 | 0.285 / 0.340 | 0.143 / 0.345 | 0.149 / 0.589 |
| 64 × 4 KiB | 0.614 / 0.614 | 0.162 / 0.618 | 0.161 / 0.626 | 0.165 / 0.831 |
| 2 × 8 bytes, slow second query | 13.089 / 13.090 | 12.795 / 12.802 | 0.354 / 13.348 | 0.330 / 12.871 |
| Same, with client pause | 13.309 / 20.130 | 13.097 / 19.922 | 0.399 / 12.846 | 0.346 / 13.069 |

With larger replies PostgreSQL delivered data early even without Flush. Small replies could
remain buffered behind a slow query. For the slow pair the first-result p95 fell from 15.434 ms
to 0.451 ms with one Flush. Total p95 stayed close at 15.435 and 15.538 ms. Overlap helped
when the client had work to do between results. The experiment simulates that work with
`usleep(5000)` and the slow query with `pg_sleep(0.010)`. Scheduling can extend both delays.
Only the first response was time-sensitive here. A Flush after query one cannot guarantee
early delivery of query two in a longer group.

## Network delay

The [latency runner](../../src/Postgres/Tests/Benchmark/pipeline-latency.sh) starts a separate
PostgreSQL 18 instance on a private Docker bridge. Linux `tc netem` delays outgoing packets
on both the server and the PHP container. The configured round-trip delay is twice the
one-way setting. A single parameterized SELECT on the established connection measures the
effective cost of one exchange, including SQL execution, driver overhead and scheduling.
The probe is especially useful when the configured delay is below a millisecond.

Each mode gets eight warm-ups and 24 timed samples per workload. The order rotates after
each round. Read totals cover 64 anonymous SELECTs returning eight bytes each. The write
case uses 16 UPDATEs on distinct rows of a logged table with `RETURNING id`, `fsync` and
`synchronous_commit` enabled. The harness verifies each returned ID and the final counter
on every row. There is no explicit transaction.

- `serial` sends the next command only after ReadyForQuery.
- `sync-all` appends Sync to each command and sends them all before waiting. Both modes
  have one implicit transaction per command and time the first ReadyForQuery.
- `sync-packed` and `group-packed` submit preassembled bytes in a single call to the
  transport, with one Sync per command or one final Sync respectively. Assembly time
  is excluded. One submission can still require several TCP packets.
- The four original modes keep one implicit transaction per group. CommandComplete
  can precede commit, so the first response in a Flush variant cannot confirm durability.

### 64 reads

Median total time in milliseconds on PHP 8.5.13 and PostgreSQL 18.6. The first column is
the configured delay in both directions combined. The probe is a separate single SELECT.

| Added delay | Probe | Serial | Group | Flush first | Flush all | Sync all | Sync packed | Group packed |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 0 | 0.025 | 1.545 | 0.335 | 0.353 | 0.607 | 0.632 | 0.662 | 0.301 |
| 1 | 1.798 | 127.944 | 3.936 | 4.396 | 4.540 | 4.561 | 4.155 | 2.838 |
| 5 | 6.779 | 434.797 | 8.588 | 7.816 | 8.241 | 8.727 | 7.508 | 6.921 |
| 20 | 27.532 | 1705.553 | 26.491 | 26.672 | 26.930 | 25.594 | 27.357 | 25.966 |

At 20 ms of added delay all pipelined strategies finished in roughly one measured exchange.
Their total p95 values were between 28.9 and 29.7 ms. The small differences in median time
are within the variation of this run. Sending one Sync per query preserved the latency
benefit because the client kept submitting commands while replies were in flight.

When query two included a 10 ms server sleep and the network added 5 ms, the first
result took 19.645 ms with one final Sync, 6.715 ms with a selective Flush and 6.546 ms
with independent Syncs. Total times were 19.646, 20.112 and 19.820 ms respectively.
The early response matters when the caller can start useful work before the second result.

### 16 writes

Median total time in milliseconds. One final Sync commits all 16 updates together.
Sync per command commits each update independently, even when sent in one write.

| Added delay | Serial | Group | Flush first | Flush all | Sync all | Sync packed | Group packed |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 0 | 1.749 | 0.408 | 0.413 | 0.487 | 1.386 | 1.365 | 0.396 |
| 1 | 32.254 | 3.029 | 3.069 | 3.547 | 5.335 | 5.035 | 2.788 |
| 5 | 118.940 | 9.107 | 8.194 | 7.766 | 10.253 | 9.645 | 7.478 |
| 20 | 434.723 | 26.182 | 25.620 | 26.608 | 27.905 | 25.994 | 24.045 |

With no added delay the independent Syncs took 3.4 times as long as a single group.
That difference includes transaction and storage costs. The two strategies also give
different rollback guarantees. Choose the transaction boundary before optimizing transport.

The [complete latency results](postgres-pipeline-latency.csv) include first and total p50
and p95 for every mode. Each delay was tested once. The queues reported zero dropped
packets. No bandwidth limit or variable delay was configured. Docker scheduling still
contributed to the observed times. For example, with 5 ms added, the two modes that send
the same bytes without Flush (`group` and `progressive`) differed by about 1 ms in total
median read time. Small differences between modes should be treated cautiously.

## Mapped Table writes

The [Mapped Table benchmark](../stored-state/mapped-table-postgres-benchmark.md#compare-pipelined-flushes)
uses the actual DBAL pipeline and checks the resulting rows. To isolate the cost of Flush,
both variants retain group synchronization and validation. Each workload used 1,000 rows,
groups of 64 commands and six runs per variant. Times are medians of the six run medians in ms.

| Workload | Commands | Current | Flush all | Change |
| --- | ---: | ---: | ---: | ---: |
| Optional updates | 1,000 | 12.458 | 16.313 | +31% |
| Conditional updates | 1,000 | 13.246 | 16.921 | +28% |
| Owner memberships | 8 | 7.480 | 7.474 | <1% |

For conditional updates the six medians ranged from 12.934 to 14.512 ms with the current
driver and from 16.437 to 19.242 ms with Flush. The membership workload already batches SQL
and shows no clear change.

## Reproduce

### Run the latency comparison

Run the following from the checkout root after Composer setup. Set `ULTRA_PHP_IMAGE` to
a PHP 8.5 CLI image with `tc` from iproute2. The runner needs Docker with Linux netem and
`NET_ADMIN` in the disposable network namespaces. It removes its server, anonymous volume
and network on exit. Arguments are one-way delays in microseconds. The runner prints
the p50 and p95 in milliseconds and the queue statistics for both directions.

```sh
SAMPLES=24 sh src/Postgres/Tests/Benchmark/pipeline-latency.sh 0 500 2500 10000
```

### Direct network

Reference revision `228ca798` used PHP 8.5.13 CLI with Xdebug off, Doctrine DBAL 4.6.0 and
PostgreSQL 18.6 on the [direct Docker network](../development.md#direct-postgresql-benchmarks)
without TLS. Run from the repository root in the PHP container with a writable temporary
directory. Each read run rotates mode order and records 100 samples after eight warm-ups
per mode. Each write run records 21 samples after five warm-ups. Reverse the order of the
two write variants in alternate pairs.

```sh
export XDEBUG_MODE=off
export ULTRA_TEST_POSTGRES_DSN='ultra-pgsql://ultra:ultra@postgres:5432/ultra_test?sslmode=disable'
for run in 1 2 3; do
    php src/Postgres/Tests/Benchmark/pipeline-flush.php 100
done

# Load a temporary copy of PipelineGroup with the five-byte Flush appended before send.
variant=$(mktemp)
trap 'rm -f "$variant"' EXIT
sed '/^        \$this->session->send/i\
        $request .= "H\\0\\0\\0\\x04";
' src/Postgres/Runtime/Internal/PipelineGroup.php > "$variant"
for mode in current flush flush current current flush flush current current flush flush current; do
    echo "$mode"
    prepend=
    if [ "$mode" = flush ]; then prepend=$variant; fi
    php -d "auto_prepend_file=$prepend" examples/mapped-table-sql/bin/benchmark-flush.php \
        update-optional update-alternating owner-memberships --rows=1000 --samples=21 --pipeline
done
```
