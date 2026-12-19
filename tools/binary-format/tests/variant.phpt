--TEST--
Variants consume a tag and only its selected payload, preserving partial reads and scalar types
--FILE--
<?php

use Binary\Format as F;
use Binary\Reader;

function check(mixed $actual, mixed $expected): void
{
    if ($actual !== $expected) {
        throw new Exception('Unexpected result at line ' . debug_backtrace()[0]['line']);
    }
}

function invalid(Closure $operation): void
{
    try {
        $operation();
    } catch (ValueError|Binary\DecodeException) {
        return;
    }
    throw new Exception('Expected failure at line ' . debug_backtrace()[0]['line']);
}

$word = F::uint16BE();
$label = str_repeat('yes', 3);
$cases = [0 => null, 1 => true, 2 => false, 3 => -5, 4 => &$label, 5 => 1.5, 6 => &$word];
$item = F::variant(tag: F::uint8(), cases: $cases);
$cases[0] = 77;
$word = F::bytes();
$label = 'no';
unset($cases);
check($item->unpackAll(["\0", "\1", "\2", "\3", "\4", "\5", "\6\1\2"]), [null, true, false, -5, 'yesyesyes', 1.5, 258]);
invalid(fn() => $item->unpack("\1x"));
invalid(fn() => $item->unpackAll(["\1", "\x07"]));
$reader = new Reader("\6\0");
invalid(fn() => $reader->read($item));
check($reader->remaining(), 2);

$list = F::listOf($item, F::uint16BE());
check($list->unpack("\0\0"), []);
$wire = pack('n', 513) . str_repeat("\4", 512) . "\6\0\x2a";
$result = array_fill(0, 512, 'yesyesyes');
$result[] = 42;
check($list->unpack($wire), $result);
invalid(fn() => $list->unpackAll([$wire, substr($wire, 0, -1)]));
invalid(fn() => $list->unpack(substr($wire, 0, -3) . "\x07"));
invalid(fn() => $list->unpack("\0\2\6ab"));

$cell = F::lengthPrefixed(F::bytes(), F::uint8());
$nested = F::variant(F::int16BE(), [-2 => F::record(['v' => $cell]), 300 => $item]);
check(F::listOf($nested, 2)->unpack(pack('n', -2) . "\1a" . pack('n', 300) . "\3"), [['v' => 'a'], -5]);
$rest = F::variant(F::uint8(), [1 => F::bytes(), 2 => 42]);
invalid(fn() => F::listOf($rest, 2));
invalid(fn() => F::record([$rest, $item]));
check(F::lengthPrefixed($rest, F::uint8())->unpack("\4\1abc"), 'abc');
invalid(fn() => F::lengthPrefixed($item, F::uint8())->unpack("\2\6a"));

foreach ([
    [F::int8(), '80', -128],
    [F::int16BE(), '8000', -32768],
    [F::int64BE(), '8000000000000000', PHP_INT_MIN],
    [F::uint64BE(), '7fffffffffffffff', PHP_INT_MAX],
    [F::float32BE(), 'bfa00000', -1.25],
    [F::float64BE(), '4004000000000000', 2.5],
] as [$format, $hex, $expected]) {
    $bytes = hex2bin($hex);
    check($format->unpack($bytes), $expected);
    invalid(fn() => $format->unpack(substr($bytes, 0, -1)));
    if (is_int($expected)) {
        check(F::variant($format, [$expected => 'ok'])->unpack($bytes), 'ok');
    }
}
$min = pack('J', PHP_INT_MIN);
invalid(fn() => F::uint64BE()->unpack($min));
invalid(fn() => F::lengthPrefixed(F::bytes(), F::int64BE(), includesPrefix: true)->unpack($min));
check(F::lengthPrefixed(F::bytes(), F::int64BE(), PHP_INT_MIN)->unpack($min), null);
check(F::record([$cell], F::int8())->unpack("\1\1x"), ['x']);
check(F::record([F::lengthPrefixed(F::bytes(), F::int16BE())])->unpack("\0\1x"), ['x']);

invalid(fn() => F::variant(F::float32BE(), [0]));
invalid(fn() => F::variant(F::uint8(), []));
invalid(fn() => F::variant(F::uint8(), ['key' => 1]));
invalid(fn() => F::variant(F::uint8(), [-1 => 1]));
invalid(fn() => F::variant(F::uint8(), [256 => 1]));
invalid(fn() => F::variant(F::int8(), [128 => 1]));
invalid(fn() => F::variant(F::uint8(), [$item, [1]]));
invalid(fn() => F::variant(F::uint8(), [new stdClass()]));
$deep = F::uint8();
for ($i = 1; $i < 64; ++$i) {
    $deep = F::variant(F::uint8(), [$deep]);
}
invalid(fn() => F::variant(F::uint8(), [$deep]));
echo "OK\n";
?>
--EXPECT--
OK
