--TEST--
BinaryFormat freezes field references, preserves binary values and handles numeric boundaries
--FILE--
<?php

$spec = 'int';
$format = new BinaryFormat(['id' => &$spec, -2 => "=\0", 'v' => 'float'], 'C');
$spec = 'string';
$record = "\x05+0042\x01\0";
foreach (['Infinity' => INF, '-Infinity' => -INF, str_repeat('0', 80) . '0.5' => 0.5] as $text => $value) {
    $buffer = $record . chr(strlen($text)) . $text;
    $row = ['id' => 42, -2 => true, 'v' => $value];
    if (
        $format->unpackAll([&$buffer]) !== [$row]
        || $format->unpackMany($buffer, PHP_INT_MAX) !== [[$row], strlen($buffer)]
    ) {
        throw new Exception('Numeric conversion or reference mismatch');
    }
}
var_dump(is_nan($format->unpack($record . "\x03NaN")['v']));
var_dump(fdiv(1, $format->unpack($record . "\x02-0")['v']));
var_dump(new BinaryFormat([], countFormat: 'C')->unpackMany("\0\0", 1) === [[[]], 1]);
var_dump(new BinaryFormat([])->unpackMany('xx', 2, marker: 'x') === [[[], []], 2]);
var_dump(new BinaryFormat(['string'], 'C', 0)->unpack("\0") === [null]);
foreach (['', '1e', "2\0", '23 ', 'NaNx', str_repeat('7', 80) . 'x'] as $invalid) {
    try {
        $format->unpack($record . chr(strlen($invalid)) . $invalid);
        throw new Exception('Expected invalid float');
    } catch (ValueError) {
    }
}
?>
--EXPECT--
bool(true)
float(-INF)
bool(true)
bool(true)
bool(true)
