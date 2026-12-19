# BinaryFormat

The optional `binary_format` extension and the [PHP polyfill](polyfill/composer.json)
decode records made of length-prefixed fields. Both expose the global class
`BinaryFormat` and the function `unpack_uint32_be()`. They require 64-bit PHP 8.5
or newer and have no database dependencies.

## Build and test

Use development headers matching the target PHP installation, phpize, Autoconf,
Make and a C compiler. Run these commands from the repository root in one shell.
The build stays outside the checkout. The tests exercise both implementations.

```sh
build=$(mktemp -d)
cp -R tools/binary-format/. "$build/"
(
    cd "$build"
    phpize
    ./configure --enable-binary-format
    make
    php -n -d extension="$build/modules/binary_format.so" --ri binary_format
    export TEST_PHP_EXECUTABLE="$(command -v php)" NO_INTERACTION=1 REPORT_EXIT_STATUS=1
    php run-tests.php -n -d auto_prepend_file="$build/polyfill/bootstrap.php" tests
    php run-tests.php -n -d extension="$build/modules/binary_format.so" tests
)
php -d extension="$build/modules/binary_format.so" bin/phpunit src/Postgres/Tests
```

For a permanent installation run `make install` in the build directory with
permission to write to the PHP extension directory. Add `extension=binary_format`
to the relevant PHP configuration. Restart long-running workers and check
`php --ri binary_format` for the CLI used by your tests.

## Use the PHP polyfill

Require `tools/binary-format/polyfill/bootstrap.php` in a checkout, or add the
local package to a consumer's Composer configuration and run `composer update
ultra/binary-format-polyfill`. Adjust the path to the checkout.

```json
{
    "repositories": [
        {"type": "path", "url": "../ultra/tools/binary-format/polyfill"}
    ],
    "require": {
        "ultra/binary-format-polyfill": "@dev"
    }
}
```

Composer loads the PHP definitions only when the extension is absent.
The [PostgreSQL driver](../../docs/postgres/README.md#optional-native-decoding)
does not load or depend on the polyfill.

## Decode records

The constructor compiles a layout once. Each field starts with its unsigned
byte length. An optional field count precedes the first length. A null marker
consumes only the length prefix. Zero denotes an empty field unless configured
as the null marker.

```php
$format = new BinaryFormat(
    ['id' => 'int', 'label' => 'string'],
    lengthFormat: 'N',
    nullLength: 0xffffffff,
    countFormat: 'n',
);
$first = pack('nN', 2, 2) . '42' . pack('N', 3) . 'Ada';
$second = pack('nN', 2, 1) . '7' . pack('N', 0xffffffff);

$format->unpack($first); // ['id' => 42, 'label' => 'Ada']
$format->unpackAll([$first, $second], start: 1); // [['id' => 7, 'label' => null]]
```

The layout preserves PHP array keys in insertion order. Both prefix formats use
PHP pack codes. Use `C` for one byte, `n` or `N` for two or four big-endian
bytes, and `v` or `V` for two or four little-endian bytes. By default lengths
use `N`, with no field count or null marker.

| Field encoding | Result |
| --- | --- |
| `string` | Unmodified bytes |
| `int` | Signed decimal text converted to a PHP integer |
| `float` | Decimal text converted to a float, including Infinity, -Infinity and NaN |
| `=yes` | Boolean from a byte comparison with the literal after the equals sign |
| `int16_be`, `int32_be`, `uint32_be`, `int64_be` | Big-endian integer |
| `float32_be`, `float64_be` | Big-endian IEEE 754 value converted to a PHP float |

`unpack()` consumes exactly one record. `unpackAll()` accepts a list of complete
record strings and a zero-based starting index. Invalid layouts, truncated
records, trailing bytes, invalid conversions and out-of-range positions raise
`ValueError`. The standalone `unpack_uint32_be($buffer, $offset = 0)` reads
four bytes at a byte offset and returns an unsigned 32-bit value as a PHP integer.

## Decode a bounded batch

`unpackMany()` returns up to `$limit` decoded records and the next absolute byte
offset. The limit applies to the current buffer. It does not allocate space for
missing rows or trigger I/O.
The default consumes consecutive records with the same layout. A marker and an outer
size prefix can delimit each record. The size is the number of payload bytes plus
`sizeIncludes`. For example, an outer big-endian size that includes its own four bytes
uses `sizeFormat: 'N', sizeIncludes: 4`.

```php
[$rows, $next] = $format->unpackMany($first . $second, limit: 1);
[$rest, $next] = $format->unpackMany($first . $second, 1, $next);

$frame = static fn(string $row) => 'D' . pack('N', 4 + strlen($row)) . $row;
[$rows, $next] = $format->unpackMany(
    $frame($first) . $frame($second),
    limit: 32,
    offset: 0,
    marker: 'D',
    sizeFormat: 'N',
    sizeIncludes: 4,
);
```

A different marker or a partial record stops the scan without consuming the next
record. The caller handles other message types, retains the incomplete tail across
reads and checks for unexpected end of input. A complete frame with invalid contents
raises `ValueError`. An unframed layout must consume at least one byte per record.

## Compare DBAL decoding paths

Use the [PostgreSQL benchmark setup](../../docs/postgres/README.md#verification-and-performance)
with the extension disabled in the default CLI configuration. From the repository
root, run the same 32-row queries with PHP's built-in functions, the polyfill,
and the compiled module. The [benchmark bootstrap](benchmark-polyfill.php)
overrides the extension check only in isolated PHPBench workers. It must stay
outside application autoloading.

```bash
bench=(bin/phpbench run src/Postgres/Tests/Benchmark/DbalBench.php
    --filter='benchUltra(Associative|Numeric)$' --iterations=10 --revs=10 --report=aggregate)
"${bench[@]}"
"${bench[@]}" --bootstrap=tools/binary-format/benchmark-polyfill.php
"${bench[@]}" --php-config="{\"extension\":\"$build/modules/binary_format.so\"}"
```
