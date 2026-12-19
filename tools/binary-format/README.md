# Binary

A development version of a PHP extension for describing, reading and writing
binary values in memory. It requires 64-bit PHP 8.5 or later. The extension
has no database dependency. [Public declarations](binary.stub.php) are for
editors and static analysis. Do not load the stub at runtime.

```php
use Binary\Format as F;

$point = F::record(['x' => F::int16LE(), 'y' => F::int16LE()]);
$line = F::listOf($point, count: F::uint16BE());

$bytes = $line->pack([['x' => 3, 'y' => -2]]);
assert(bin2hex($bytes) === '00010300feff');
assert($line->unpack($bytes) === [['x' => 3, 'y' => -2]]);
```

## Build and test

Use matching PHP CLI and development headers, phpize, Autoconf, Make and a C
compiler. Run these commands from the repository root in one shell. This keeps
the build outside the checkout and does not change the default PHP installation.

```sh
build=$(mktemp -d)
cp -R tools/binary-format/. "$build/"
module="$build/modules/binary.so"
(
    set -e
    cd "$build"
    phpize
    ./configure --enable-binary
    make
    php -n -d extension="$module" --ri binary
    export TEST_PHP_EXECUTABLE="$(command -v php)" NO_INTERACTION=1 REPORT_EXIT_STATUS=1
    php -n run-tests.php -n -d extension="$module" tests
)
php -d extension="$module" bin/phpunit src/Postgres/Tests
```

For an optimization control, repeat in a fresh directory using
`CPPFLAGS=-DBINARY_DISABLE_FLATTEN ./configure --enable-binary`. Both builds
must accept the same declarations, produce the same bytes and report the same
failure modes. For a permanent installation use `make install` in the build
directory, configure `extension=binary` and restart long-lived workers.

## Formats

Construct a format once and reuse it across messages. Factories take other
formats as arguments. The resulting graph is immutable. PHP handles transport
and selects a format. The extension performs the entire traversal in memory.

- `int8()` and `uint8()` read and write single bytes. Use `int16BE()`,
  `uint16BE()`, `int32BE()`, `uint32BE()`, `int64BE()` and `uint64BE()` for
  big-endian integers. Replace `BE` with `LE` for little endian. Values must
  be PHP integers within range. Unsigned 64-bit values above `PHP_INT_MAX`
  cannot be represented.
- `float32BE()`, `float64BE()`, `float32LE()` and `float64LE()` use PHP
  floats. Packing a 32-bit float rounds to single precision and rejects
  finite overflow. The wire representation of a NaN may change.
- `bytes(4)` accepts exactly four bytes. `bytes()` takes the remaining bytes
  in the current slice. `literal('D')` verifies and returns those bytes.
  Pass the same literal when packing.
- `decimalInteger()` and `decimalFloat()` convert numeric text in the current
  slice. Packing produces decimal text, so leading zeros and other original
  spelling choices may change. The floating-point format also handles
  `Infinity`, `-Infinity` and `NaN`.
- `record($fields, countPrefix: $type)` preserves keys and wire order. The
  optional integer prefix verifies or writes the number of fields. Packing
  requires exactly the declared keys and writes them in declaration order.
- `listOf($item, count: $count)` uses a PHP list. `mapOf($key, $value, count: $count)`
  reads alternating keys and values into a PHP array. The count is a positive
  fixed integer or an integer format. A wire count may be zero. Dynamic
  counts are derived from the array when packing. Map counts measure pairs.
- PHP map keys must be integers or strings. Duplicate keys after PHP key
  conversion fail, including `1` and `"1"` in one map. Canonical decimal
  integer keys are converted back to strings for byte-string key formats.
- `lengthPrefixed($value, $length, nullLength: null, includesPrefix: false)`
  measures bytes. An explicit null marker consumes only the prefix. When
  `includesPrefix` is true the size includes the prefix itself. The child
  must consume its entire slice. Packing fills in the size and rejects
  overflow and collisions with the null marker.

Fields consuming the rest of a slice must be last. Repeating them requires
an explicit boundary, usually a length prefix. Fixed byte lengths are positive.

### One buffer or several

`unpack(string $buffer)` consumes exactly one complete value, including any
nested collections. `unpackAll(array $buffers, int $start = 0)` applies the
same format to independent complete strings and returns a fresh list. The
starting position counts input strings. It may equal the input count.
A short element cannot borrow bytes from the next element.

```php
use Binary\Format as F;

$id = F::uint16BE();
assert($id->unpackAll(["skip", "\0\1", "\0\2"], start: 1) === [1, 2]);
assert(F::listOf($id, count: 2)->unpack("\0\1\0\2") === [1, 2]);
```

### Tagged values

`variant($tag, $cases)` reads an integer and selects a case by its exact
value. A case may be a format, a scalar, null or an empty array. A constant
consumes only the tag. Unknown tags fail. Unpacking returns only the selected
value. When packing a payload, provide `[$tag, $payload]` to select its
encoding. A constant can be passed directly if exactly one case matches it
strictly. Explicit pairs also work for constants.

```php
use Binary\Format as F;

$choice = F::variant(F::uint8(), [
    0 => null,
    1 => F::int16BE(),
    2 => F::int32BE(),
]);

assert($choice->pack(null) === "\0");
assert($choice->pack([1, 42]) === "\1\0\x2a");
assert($choice->unpack("\2\0\0\0\x2a") === 42);
```

The integer 42 alone cannot tell the encoder which width to use. Preserve
such choices in application code if the original bytes matter. A PHP array
key cannot carry a tag/payload pair. For maps with tagged payload keys,
choose a concrete key format for writing or encode the keys in PHP.

### Maps and recursion

`recursive($define)` calls the factory once with a placeholder. Each path
back to the placeholder must consume input first. The definition must use
the placeholder and have a known boundary. A placeholder cannot be used on
its own. Both directions limit declarations and active traversal to 64
format levels. A variant and its selected container each count as one
level. Siblings share the same depth.

```php
use Binary\Format as F;

$name = F::lengthPrefixed(F::bytes(), F::uint8());
$node = F::recursive(static fn(F $self) => F::record([
    'id' => F::uint8(),
    'children' => F::mapOf($name, $self, count: F::uint8()),
]));

$tree = ['id' => 1, 'children' => ['foo' => ['id' => 2, 'children' => []]]];
assert($node->pack($tree) === "\x01\x01\x03foo\x02\x00");
assert($node->unpack($node->pack($tree)) === $tree);
```

## Reading sequentially

`new Binary\Reader($buffer, $offset = 0)` starts a cursor at a byte offset.
Use `read($format)`, `readBytes($length)` or a typed method such as
`readUInt32BE()`. `remaining()` reports the unread byte count. Each failed
read preserves the cursor. Earlier successful calls stay committed.
`Binary\read_uint32_be($buffer, $offset = 0)` is available for a direct
four-byte lookup without creating a cursor.

```php
use Binary\Format as F;
use Binary\Reader;

$field = F::lengthPrefixed(F::bytes(), F::uint8());
$reader = new Reader("\x03one\x03two");
assert($reader->read($field) === 'one');
assert($reader->read($field) === 'two');
assert($reader->remaining() === 0);
```

For partial input, catch `Binary\IncompleteDataException` before its parent
`Binary\DecodeException`. Retain the unread tail and create a new reader when
more bytes arrive. A malformed complete slice cannot be fixed by appending
bytes. Decode exceptions expose the starting byte `$offset` of the failed
operation and a nullable `$index` for the failing string in a batch.
`unpackAll()` never returns a partial result. Invalid declarations, numeric
ranges on write and incompatible pack values raise `ValueError`. PHP argument
types are enforced independently.

## Migration

This development version replaces `binary_format` with `binary`. Change
the build flag, module name and detection together. The native module exports
only namespaced symbols. Replace `new BinaryFormat(...)` with a record of
length-prefixed fields. Use `Binary\read_uint32_be()` for the old offset
helper. For repeated values in a single buffer use a list or a reader.

```php
use Binary\Format as F;

$field = static fn(F $type) => F::lengthPrefixed($type, F::int32BE(), nullLength: -1);
$row = F::record([
    'id' => $field(F::decimalInteger()),
    'name' => $field(F::bytes()),
    'active' => $field(F::variant(F::uint8(), [0x74 => true, 0x66 => false])),
], countPrefix: F::uint16BE());

$data = ['id' => 42, 'name' => null, 'active' => true];
assert($row->unpack($row->pack($data)) === $data);
```

The [PostgreSQL driver](../../docs/postgres/README.md#optional-native-decoding)
uses the new module when loaded. It keeps its built-in PHP fallback.
The [legacy polyfill](polyfill/composer.json) remains a separate implementation
of the previous global class for existing consumers. It provides no
`Binary\Format`, `Binary\Reader` or encoding. Run its tests from the build
directory with `php -n run-tests.php -n -d auto_prepend_file="$build/polyfill/bootstrap.php" polyfill/tests`.

## Benchmarks

Use the module built above. The [format benchmark](benchmarks/compare.php)
checks decoded results and compares encoded bytes against PHP's `pack()`.
It covers offset lookups, sequences, rows, framed records, nested paths and
MQTT-style string pairs. For joined rows the input is already contiguous.
No concatenation is charged. The comparison for separate strings includes
the PHP loop or the native batch.

```sh
php -n -d extension="$module" -d opcache.enable_cli=1 -d opcache.jit=disable \
    tools/binary-format/benchmarks/compare.php
```

The [MessagePack benchmark](benchmarks/messagepack.php) also needs the
path of a matching `msgpack` module. Its [recursive declaration](benchmarks/messagepack-format.php)
covers scalar values, maps and lists. It rejects extension tags, including
timestamps. It decodes text and binary as byte strings without validating
UTF-8. Both empty maps and empty lists decode to `[]`. The comparison measures
decoding exclusively.

```sh
php -n -d extension="$module" -d extension="$msgpack" \
    -d msgpack.php_only=0 -d msgpack.assoc=1 -d opcache.enable_cli=1 -d opcache.jit=disable \
    tools/binary-format/benchmarks/messagepack.php
```

Each runner checks the expected result, warms up twice, rotates subjects and
prints 15 samples in TSV form. Repeat in fresh processes. These measurements
exclude I/O. See [design notes](design.md) for the trade-offs.

## Compare DBAL decoding paths

Use the [PostgreSQL setup](../../docs/postgres/README.md#verification-and-performance)
with the extension disabled in the default CLI configuration. Run both cases
from the repository root.

```bash
bench=(bin/phpbench run src/Postgres/Tests/Benchmark/DbalBench.php
    --filter='benchUltra(Associative|Numeric)$' --iterations=10 --revs=10 --report=aggregate)
"${bench[@]}"
"${bench[@]}" --php-config="{\"extension\":\"$module\"}"
```
