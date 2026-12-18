# BinaryFormat experiment

This standalone PHP extension decodes records made of length-prefixed fields.
It has no database dependencies. Ultra's PHP driver works independently of it.

## Build and test

Use 64-bit PHP 8.5 with matching development headers, phpize, Autoconf, Make
and a C compiler. From the repository root, build in a temporary directory
to keep generated files outside the checkout.

```sh
build=$(mktemp -d)
cp -R tools/binary-format/. "$build/"
cd "$build"
phpize
./configure --enable-binary-format
make
make test TESTS=tests
php -n -d extension="$build/modules/binary_format.so" --ri binary_format
```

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
