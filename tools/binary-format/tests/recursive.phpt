--TEST--
Recursive formats bind once, enforce depth and preserve the cursor on incomplete maps
--FILE--
<?php
use Binary\Format as F;
use Binary\Reader;

require __DIR__ . '/../benchmarks/messagepack-format.php';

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

$map = F::mapOf(key: F::bytes(1), value: F::uint16BE(), count: F::uint8());
check($map->unpack("\2x\0\1y\0\2"), ['x' => 1, 'y' => 2]);
check($map->unpack("\0"), []);
invalid(fn() => $map->unpack("\2x\0\1x\0\2"));
invalid(fn() => F::mapOf(F::bytes(), F::uint8(), 1));
invalid(fn() => F::mapOf(F::uint8(), F::bytes(), 1));
invalid(fn() => F::mapOf(F::uint8(), F::uint8(), 0));
invalid(fn() => F::mapOf(F::uint8(), F::uint8(), F::float32BE()));

$builds = 0;
$tree = F::recursive(static function (F $self) use (&$builds, &$escaped, &$partial): F {
    ++$builds;
    $escaped = $self;
    $partial = F::listOf($self, count: F::uint8());
    return F::variant(F::uint8(), [0 => F::uint8(), 1 => $partial, 2 => F::mapOf(F::bytes(1), $self, 1)]);
});
$wire = "\2k\1\2\0\3\2x\0\4";
$value = ['k' => [3, ['x' => 4]]];
check($tree->unpackAll([$wire, $wire]), [$value, $value]);
check($builds, 1);
invalid(fn() => $escaped->unpack($wire));
invalid(fn() => $partial->unpack("\0"));
invalid(fn() => F::recursive(fn(F $self) => F::variant(F::uint8(), [$self, $escaped])));
invalid(fn() => F::recursive(fn(F $self) => $self));
invalid(fn() => F::recursive(fn(F $self) => F::record([F::listOf($self, 1)])));
invalid(fn() => F::recursive(fn(F $self) => F::mapOf($self, F::uint8(), 1)));
invalid(fn() => F::recursive(fn(F $self) => F::variant(F::uint8(), [$self, F::bytes()])));
invalid(fn() => F::recursive(fn(F $self) => F::uint8()));
invalid(fn() => F::recursive(fn(F $self) => 0));
try {
    F::recursive(fn(F $self) => throw new LogicException('from factory'));
    throw new Exception('Lost callback exception');
} catch (LogicException $e) {
    check($e->getMessage(), 'from factory');
}

$linked = F::recursive(fn(F $self) => F::variant(F::uint8(), [null, $self]));
check($linked->unpack(str_repeat("\1", 63) . "\0"), null);
invalid(fn() => $linked->unpack(str_repeat("\1", 64) . "\0"));
$outer = F::recursive(fn(F $self) => F::variant(F::uint8(), [$tree, F::record([$linked, $self])]));
check($outer->unpack("\1\1\0\0" . $wire), [null, $value]);
$lists = F::recursive(fn(F $self) => F::listOf($self, count: F::uint8()));
check($lists->unpack("\2\0\1\0"), [[], [[]]]);
$records = F::recursive(fn(F $self) => F::record(['v' => F::uint8(), 'children' => F::listOf($self, F::uint8())]));
check($records->unpack("\1\1\2\0"), ['v' => 1, 'children' => [['v' => 2, 'children' => []]]]);
$prefixed = F::recursive(fn(F $self) => F::lengthPrefixed($self, F::uint8(), nullLength: 0));
check($prefixed->unpack("\2\1\0"), null);
unset($tree, $outer);
invalid(fn() => $escaped->unpack($wire));

$message = messagePackFormat();
$event = "\x83\xa2id\x2a\xa4tags\x92\xa3php\xa5ultra\xa6active\xc3";
$decoded = ['id' => 42, 'tags' => ['php', 'ultra'], 'active' => true];
check($message->unpack($event), $decoded);
check($message->unpack(hex2bin('df00000001a16bdd000000039080a0')), ['k' => [[], [], '']]);
check($message->unpack(hex2bin('de0002ffda000178a23031c40100')), [-1 => 'x', '01' => "\0"]);
check($message->unpack(hex2bin('8101de0000')), [1 => []]);
check($message->unpack(hex2bin('81a131c0')), [1 => null]);
$empty = [42 => null];
unset($empty[42]);
$decodedEmpty = F::variant(F::uint8(), [$empty])->unpack("\0");
$decodedEmpty[] = true;
check($decodedEmpty, [true]);
foreach (['8201c0a131c3', '82a161c0a161c0', '81c0c3', '8190c3', '81c3c0', '81ca3fa00000c0', 'dfffffffff'] as $bad) {
    $data = hex2bin($bad);
    invalid(fn() => $message->unpackAll([$event, $data]));
    $r = new Reader($data);
    invalid(fn() => $r->read($message));
    check($r->remaining(), strlen($data));
}
for ($i = 0; $i < strlen($event); ++$i) {
    $tail = substr($event, 0, $i);
    $r = new Reader($event . $tail);
    check($r->read($message), $decoded);
    invalid(fn() => $r->read($message));
    check($r->remaining(), $i);
}
echo "OK\n";
?>
--EXPECT--
OK
