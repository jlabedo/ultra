--TEST--
BinaryFormat rejects invalid layouts, incomplete records, overflow and bad offsets
--FILE--
<?php
function invalid(Closure $operation): void
{
    try {
        $operation();
    } catch (ValueError) {
        return;
    }
    throw new Exception('Expected a ValueError');
}

invalid(fn() => new BinaryFormat(['int', 'unknown']));
invalid(fn() => new BinaryFormat([], 'NN'));
invalid(fn() => new BinaryFormat([], 'C', 256));
invalid(fn() => new BinaryFormat([], countFormat: 'q'));
invalid(fn() => unpack_uint32_be('abc'));
invalid(fn() => unpack_uint32_be('abcd', -1));
invalid(fn() => unpack_uint32_be('abcd', PHP_INT_MAX));
$format = new BinaryFormat(['name' => 'string', 'n' => 'int'], countFormat: 'n');
$record = pack('nN', 2, 5) . 'hello' . pack('N', 2) . '42';
for ($i = 0; $i < strlen($record); ++$i) {
    invalid(fn() => $format->unpackAll([$record, substr($record, 0, $i)]));
}
invalid(fn() => $format->unpack($record . 'x'));
invalid(fn() => $format->unpack(pack('n', 1) . substr($record, 2)));
invalid(fn() => $format->unpackAll([1 => $record]));
invalid(fn() => $format->unpackAll([$record], -1));
invalid(fn() => $format->unpackAll([$record], 2));
invalid(fn() => $format->unpackAll([$record, null]));
invalid(fn() => (new BinaryFormat(['int32_be'], 'C'))->unpack("\x03abc"));
foreach (['', '+', '1x', '9223372036854775808', '-9223372036854775809'] as $text) {
    invalid(fn() => (new BinaryFormat(['int'], 'C'))->unpack(chr(strlen($text)) . $text));
}
var_dump($format->unpack($record));
?>
--EXPECT--
array(2) {
  ["name"]=>
  string(5) "hello"
  ["n"]=>
  int(42)
}
