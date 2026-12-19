--TEST--
Format packs both byte orders and derives counts, lengths and null prefixes
--FILE--
<?php
use Binary\Format as F;
use Binary\Reader;

function check(bool $ok): void {
    if (!$ok) throw new Exception('Failed at line ' . debug_backtrace()[0]['line']);
}
function rejects(F $format, mixed $value): void {
    try {
        $format->pack($value);
    } catch (ValueError) {
        return;
    }
    throw new Exception('Expected rejection at line ' . debug_backtrace()[0]['line']);
}

foreach ([
    ['uint8', 'ff', 255],
    ['int8', '80', -128],
    ['uint16', 'dead', 0xdead],
    ['int16', '8001', -32767],
    ['uint32', 'feff0012', 0xfeff0012],
    ['int32', '80000001', -2147483647],
    ['uint64', '7fffffffffffffff', PHP_INT_MAX],
    ['int64', '8000000000000000', PHP_INT_MIN],
    ['float32', 'bfa00000', -1.25],
    ['float64', '4004000000000000', 2.5],
] as [$name, $hex, $value]) {
    foreach (strlen($hex) === 2 ? [''] : ['BE', 'LE'] as $order) {
        $wire = hex2bin($hex);
        if ($order === 'LE') $wire = strrev($wire);
        $method = $name . $order;
        $f = F::$method();
        check($f->pack($value) === $wire);
        check($f->unpack($wire) === $value);
        $read = 'read' . ucfirst($method);
        check(new Reader($wire)->$read() === $value);
    }
}
foreach (['uint8', 'uint16LE', 'uint32BE', 'uint64LE'] as $name) {
    rejects(F::$name(), -1);
}
rejects(F::uint8(), 256);
rejects(F::int8(), -129);
rejects(F::int16BE(), 32768);
rejects(F::int32LE(), 2147483648);
rejects(F::uint32LE(), 4294967296);
rejects(F::int64BE(), '42');
rejects(F::float32LE(), 1e50);
rejects(F::bytes(3), 'xx');
rejects(F::literal('a'), 'b');

$point = F::record(['x' => F::int16LE(), 'y' => F::int16BE()]);
$path = F::listOf($point, F::uint16LE());
$wire = hex2bin('02000100fffefeff0003');
$points = [['x' => 1, 'y' => -2], ['y' => 3, 'x' => -2]];
check($path->pack($points) === $wire);
check($path->pack($path->unpack($wire)) === $wire);
check($path->pack([]) === "\0\0");
rejects($path, [1 => $points[0]]);
rejects($point, ['x' => 1, 'z' => 2]);
rejects($point, ['x' => 1, 'y' => 2, 'z' => 3]);
rejects(F::listOf(F::uint8(), 2), [1]);
rejects(F::listOf(F::uint8(), F::uint8()), range(0, 255));
$chunk = F::lengthPrefixed(F::bytes(), F::int16LE(), -1, true);
check($chunk->pack(null) === "\xff\xff");
check($chunk->pack('') === "\2\0");
$body = str_repeat("a\0", 4096);
check($chunk->pack($body) === pack('v', strlen($body) + 2) . $body);
rejects(F::lengthPrefixed(F::bytes(), F::uint8(), 0), '');
rejects(F::lengthPrefixed(F::bytes(), F::uint8(), includesPrefix: true), str_repeat('x', 255));
$fields = [];
foreach ([F::decimalInteger(), F::bytes(), F::decimalFloat(), F::variant(F::uint8(), [116 => true, 102 => false])] as $item) {
    $fields[] = F::lengthPrefixed($item, F::int32BE(), -1);
}
$row = F::record($fields, countPrefix: F::uint16BE());
foreach ([[-42, "a\0b", 1.5, true], [PHP_INT_MIN, null, INF, false], [0, '', -INF, null]] as $data) {
    check($row->unpack($row->pack($data)) === $data);
}
check(is_nan(F::decimalFloat()->unpack(F::decimalFloat()->pack(NAN))));
$choice = F::variant(F::uint8(), [0 => null, 1 => F::int8(), 2 => F::int16BE(), 3 => false]);
check($choice->pack(false) === "\3");
check($choice->pack([2, 42]) === "\2\0\x2a");
rejects($choice, 42);
rejects($choice, [0, true]);
rejects($choice, [8, 1]);
rejects(F::variant(F::uint8(), [true, true]), true);
$tree = F::recursive(fn(F $self) => F::record([
    'id' => F::uint8(),
    'children' => F::mapOf(F::bytes(1), $self, count: F::uint8()),
]));
$node = ['id' => 1, 'children' => ['x' => ['id' => 2, 'children' => []]]];
check($tree->pack($node) === "\1\1x\2\0");
check($tree->unpack($tree->pack($node)) === $node);
$node['children']['x'] = &$node;
rejects($tree, $node);
$map = F::mapOf(F::lengthPrefixed(F::bytes(), F::uint8()), F::uint8(), 1);
check($map->pack($map->unpack("\2"."42"."\3")) === "\2"."42"."\3");
echo "OK\n";
?>
--EXPECT--
OK
