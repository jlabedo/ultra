--TEST--
Reader reads big-endian values and preserves position on a failed read
--FILE--
<?php

use Binary\Format as F;
use Binary\Reader;

use function Binary\read_uint32_be;

function invalid(Closure $operation): void
{
    try {
        $operation();
    } catch (ValueError|Binary\DecodeException) {
        return;
    }
    throw new Exception('Expected a ValueError');
}

foreach ([
    ['readUInt8', 'ff', 255],
    ['readInt8', '80', -128],
    ['readUInt16BE', 'ffff', 65535],
    ['readInt16BE', '8000', -32768],
    ['readUInt32BE', 'ffffffff', 4294967295],
    ['readInt32BE', '80000000', -2147483648],
    ['readUInt64BE', '7fffffffffffffff', PHP_INT_MAX],
    ['readInt64BE', '8000000000000000', PHP_INT_MIN],
    ['readFloat32BE', 'bfa00000', -1.25],
    ['readFloat64BE', '4004000000000000', 2.5],
] as [$method, $hex, $expected]) {
    $payload = hex2bin($hex);
    $r = new Reader('x' . $payload . 'y', 1);
    if ($r->$method() !== $expected || $r->remaining() !== 1 || $r->readBytes(1) !== 'y') {
        throw new Exception("Invalid value or cursor after {$method}");
    }
    for ($i = 0; $i < strlen($payload); ++$i) {
        $r = new Reader(substr($payload, 0, $i));
        invalid(fn() => $r->$method());
        if ($r->remaining() !== $i) {
            throw new Exception("Partial {$method} consumed input");
        }
    }
}
$r = new Reader(hex2bin('8000000000000000'));
invalid(fn() => $r->readUInt64BE());
if ($r->readInt64BE() !== PHP_INT_MIN || $r->remaining() !== 0) {
    throw new Exception('Overflow consumed input');
}

$data = "x\xff\xff\xff\xff\x01\x02";
$r = new Reader($data, 1);
var_dump(read_uint32_be($data, 1), F::uint32BE()->unpack(substr($data, 1, 4)), $r->readUInt32BE());
invalid(fn() => new Reader($data, -1));
invalid(fn() => new Reader($data, 8));
invalid(fn() => $r->__construct($data));
invalid(fn() => $r->readUInt32BE());
invalid(fn() => $r->readBytes(-1));
invalid(fn() => $r->readBytes(3));
var_dump($r->readUInt16BE(), $r->readBytes(0));
invalid(fn() => $r->readUInt16BE());

$format = F::record([
    'name' => F::lengthPrefixed(F::bytes(), F::uint8()),
    'id' => F::lengthPrefixed(F::decimalInteger(), F::uint8()),
]);
$record = "\x03a\0b\x0242";
for ($i = 0; $i < strlen($record); ++$i) {
    $tail = substr($record, 0, $i);
    $r = new Reader($record . $tail);
    if ($r->read($format) !== ['name' => "a\0b", 'id' => 42]) {
        throw new Exception('Unexpected result');
    }
    invalid(fn() => $r->read($format));
    if ($r->readBytes($i) !== $tail) {
        throw new Exception('Consumed a partial record');
    }
}
$r = new Reader("\x01x\x01?");
invalid(fn() => $r->read($format));
var_dump($r->readBytes(4) === "\x01x\x01?");
?>
--EXPECT--
int(4294967295)
int(4294967295)
int(4294967295)
int(258)
string(0) ""
bool(true)
