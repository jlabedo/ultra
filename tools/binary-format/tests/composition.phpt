--TEST--
Binary formats nest records and lists, share child formats and delimit each value
--FILE--
<?php
use Binary\Format as F;
use Binary\Reader;

function check(bool $valid): void
{
    if (!$valid) {
        throw new Exception('Failed line ' . debug_backtrace()[0]['line']);
    }
}

$point = F::record(['x' => F::int32BE(), 'y' => F::int32BE()]);
$path = F::record([
    'id' => F::uint16BE(),
    'points' => F::listOf($point, count: F::uint16BE()),
]);
$drawing = F::record([
    'version' => F::uint8(),
    'paths' => F::listOf($path, count: 2),
]);
unset($path, $point);
$data = pack('CnnNNNNnn', 1, 7, 2, 1, -2, 3, 4, 8, 0);
$expected = ['version' => 1, 'paths' => [
    ['id' => 7, 'points' => [['x' => 1, 'y' => -2], ['x' => 3, 'y' => 4]]],
    ['id' => 8, 'points' => []],
]];
check($drawing->unpack($data) === $expected);
check($drawing->unpackAll(['skip', $data, $data], start: 1) === [$expected, $expected]);
check(new Reader('x' . $data . $data, 1)->read($drawing) === $expected);

$cell = static fn(F $value) => F::lengthPrefixed($value, length: F::int32BE(), nullLength: -1);
$raw = F::listOf($cell(F::bytes()), count: F::uint16BE());
$id = $cell(F::decimalInteger());
$bytes = $cell(F::bytes());
$row = F::record([
    'id' => &$id, 'name' => $bytes, 'note' => $bytes, 'active' => $cell(F::variant(F::uint8(), [0x74 => true, 0x66 => false])),
], countPrefix: F::uint16BE());
$id = F::uint32BE();
$frame = F::record([
    'type' => F::literal('D'),
    'row' => F::lengthPrefixed($row, length: F::int32BE(), includesPrefix: true),
]);
$body = pack('nN', 4, 2) . '42' . pack('NNN', 0, -1, 1) . 't';
$wire = 'D' . pack('N', strlen($body) + 4) . $body;
$typed = ['id' => 42, 'name' => '', 'note' => null, 'active' => true];
check($raw->unpack($body) === ['42', '', null, 't']);
check($row->unpack($body) === $typed);
check($frame->unpack($wire) === ['type' => 'D', 'row' => $typed]);
check($row->unpack(substr($body, 0, -1) . 'f')['active'] === false);
$integer = $cell(F::decimalInteger());
$packed = F::record([$bytes, $integer]);
$sparse = F::record([2 => $bytes, -1 => $integer]);
$mixedKeys = F::record([0 => $bytes, 'id' => $integer]);
$pair = $packed->pack(['abc', -42]);
check($packed->unpackAll([$pair, $pair]) === [['abc', -42], ['abc', -42]]);
check($sparse->unpack($pair) === [2 => 'abc', -1 => -42]);
check($mixedKeys->unpack($pair) === [0 => 'abc', 'id' => -42]);
check($packed->unpack(pack('NN', -1, 21) . '00' . PHP_INT_MAX) === [null, PHP_INT_MAX]);
check(F::record([], F::uint8())->unpack("\0") === []);
check(F::uint32BE()->unpack(pack('N', -1)) === 4294967295);
check(F::bytes(2)->unpack("a\0") === "a\0");
check(F::decimalInteger()->unpack('-9223372036854775808') === PHP_INT_MIN);
check(F::literal("a\0")->unpack("a\0") === "a\0");
check(F::lengthPrefixed(F::bytes(), F::uint8(), 0)->unpack("\0") === null);
$tail = F::record([F::uint8(), -7 => F::bytes()]);
$packet = F::lengthPrefixed($tail, F::uint8());
check(F::listOf($packet, 2)->unpack("\x02\x01a\x01\x02") === [[1, -7 => 'a'], [2, -7 => '']]);
$mixed = F::record([
    F::lengthPrefixed(F::bytes(), F::uint8()),
    F::lengthPrefixed(F::bytes(), F::uint16BE()),
    F::lengthPrefixed(F::int32BE(), F::uint8()),
]);
check($mixed->unpack("\x01x\0\x01y\x04" . pack('N', -1)) === ['x', 'y', -1]);

// Try every possible cut inside the second value. Neither API may consume its prefix.
foreach ([[$frame, $wire], [$drawing, $data], [$raw, $body], [$row, $body], [$packed, $pair]] as [$format, $buffer]) {
    $value = $format->unpack($buffer);
    for ($i = 0; $i < strlen($buffer); ++$i) {
        $tail = substr($buffer, 0, $i);
        $reader = new Reader($buffer . $tail);
        check($reader->read($format) === $value);
        try {
            $reader->read($format);
            throw new Exception('Expected underflow');
        } catch (ValueError|Binary\DecodeException) {
        }
        check($reader->readBytes($i) === $tail);
    }
}
echo "OK\n";
?>
--EXPECT--
OK
