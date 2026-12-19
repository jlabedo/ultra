# Design notes for ext-binary

The [public contract](README.md) is the extension's test surface. Protocol
knowledge stays in PHP. The C module owns the byte cursor, bounds checks,
scalar conversions and traversal of an immutable format.

## One description in both directions

The caller composes [formats](format.h) once. A [plan](plan.h) owns its
child formats and stores the depth and slice requirements needed for
validation. Numeric formats serving as prefixes compile down to a byte order
and width. The [encoder](pack.h) derives collection counts, reserves a length
field and fills it after the payload is written. It stores the field's offset
because an allocation can move as the output grows. The buffer is private
until the entire write succeeds.

For records of bounded scalars with the same length prefix and null policy,
the [factory](format.h) stores a direct pointer to each scalar plan. The
original graph owns those plans and still drives packing. When the declared
keys form a list, the [decoder](read_plan.h) fills a packed PHP array.
Sparse, mixed and named keys retain their declared order and values. Near
the depth limit the decoder visits each node individually so that a null
length still skips its payload. The [contract tests](tests/contract.phpt)
cover the nesting limit and distinguish
incomplete input from a malformed first item in a truncated collection.

An integer may fit several representations. For a variant with payloads
the encoder therefore accepts an explicit tag and value. This keeps wire
policy in PHP. For example, the caller chooses between 16-bit and 32-bit
encodings of 42. A single decoded PHP integer cannot recover which tag the
sender chose. Similarly an empty PHP array loses the distinction between an
empty map and an empty list. The [MessagePack example](benchmarks/messagepack-format.php)
is a decoding example. A general MessagePack encoder would additionally need
a policy for tag selection, map keys and the treatment of PHP strings.

## Binding recursive formats

A recursion factory receives one placeholder. It runs only during construction.
The graph remains acyclic because the placeholder holds no reference back to
the parent. Each traversal carries its own binding. The decoder resolves
the element format once per collection because siblings share the same
binding and depth. A recursive call must be
preceded by a consuming field, a count, a length or a tag. Both reading and
writing stop at a bounded depth. [Recursive tests](tests/recursive.phpt)
exercise nested scopes, escaped placeholders and partial input.

## One buffer and separate buffers

- A counted collection is itself a value. The list format reads and writes
  one contiguous buffer.
- A [reader](reader.h) handles a sequence whose end is determined by the
  caller. Failed reads leave its cursor at the start of that operation.
- Independent buffers each have their own end. The batch operation validates
  these boundaries individually and accepts a starting index, as required by
  [buffered result fetching](../../src/Postgres/Runtime/Result.php). Joining
  strings first would copy the payload and could let a malformed record
  consume bytes belonging to another row.

The [driver](../../src/Postgres/Runtime/Internal/Columns.php) builds its four
field formats once per PHP request on first use. It shares them across
numeric and associative records, which it caches per result shape. The
direct four-byte lookup remains useful in
[Wire](../../src/Postgres/Runtime/Internal/Wire.php), which already maintains
its own offset. The module does not own transport or buffering.

## Local measurements

Medians from three fresh processes with 15 samples per process on Apple M2,
CLI OPcache on and JIT disabled. Times are nanoseconds per indicated unit.
The [benchmark commands](README.md#benchmarks) check outputs before timing.
The same input and prebuilt format are reused within each scenario.

| Workload | Unit | PHP 8.5.12 | PHP 8.6.0 |
| --- | --- | ---: | ---: |
| 32 PostgreSQL row bodies, associative batch | row | 80.15 | 80.27 |
| Same bodies, numeric batch | row | 66.77 | 65.43 |
| Same bodies, PHP loop over the associative format | row | 101.16 | 100.48 |
| 32 already joined bodies, associative list format | row | 78.41 | 78.55 |
| Encode 32 paths of variable length, format | path | 133.61 | 126.59 |
| Same paths, PHP loops with built-in pack | path | 276.84 | 296.54 |
| Decode one 32-event MessagePack array, recursive format | array | 4,925 | 4,855 |
| Same MessagePack array, ext-msgpack 3.0.1 | array | 5,761 | 5,564 |

The PostgreSQL fixtures above use literal field names. In a separate
comparison against the original native extension at `7e2e1d6b`, the driver
built the formats from a PostgreSQL row description. On PHP 8.6, the median
per-row times for a batch of 32 rows were as follows.

| Result keys | Original ns/row | Current ns/row |
| --- | ---: | ---: |
| Associative | 101.02 | 94.08 |
| Numeric | 76.94 | 65.78 |

This comparison alternated both decoders over 60 paired samples in four
processes. It excludes format construction and I/O. A separate local run of
the [DBAL workload](../../src/Postgres/Tests/Benchmark/DbalBench.php) compared
the two extensions in separate processes, alternating their order over 32
pairs. Each timed invocation fetched 100 sets of 32 rows. Across pairs, the
median change in end-to-end time was −1.7% for associative results and
−0.1% for numeric results. These figures apply to this local workload.
