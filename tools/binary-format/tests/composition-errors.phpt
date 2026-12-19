--TEST--
Composed formats reject ambiguous layouts and malformed complete values without advancing
--FILE--
<?php
use Binary\Format as F;
use Binary\Reader;

function invalid(Closure $operation): void
{
    try {
        $operation();
    } catch (ValueError|Binary\DecodeException) {
        return;
    }
    throw new Exception('Expected failure at line ' . debug_backtrace()[0]['line']);
}

invalid(fn() => F::record([]));
invalid(fn() => F::record([F::uint8(), 'string']));
invalid(fn() => F::record([F::bytes(), F::uint8()]));
invalid(fn() => F::record([F::record([F::bytes()]), F::uint8()]));
invalid(fn() => F::record(array_fill(0, 256, F::uint8()), F::uint8()));
invalid(fn() => F::record([F::uint8()], F::bytes()));
invalid(fn() => F::literal(''));
invalid(fn() => F::bytes(-1));
invalid(fn() => F::listOf(F::uint8(), -1));
invalid(fn() => F::listOf(F::uint8(), F::bytes()));
invalid(fn() => F::listOf(F::bytes(), 2));
invalid(fn() => F::lengthPrefixed(F::bytes(), F::uint8(), nullLength: -1));
invalid(fn() => F::lengthPrefixed(F::bytes(), F::int32BE(), nullLength: 0xffffffff));
invalid(fn() => F::lengthPrefixed(F::bytes(), F::decimalInteger()));
invalid(fn() => F::listOf(F::bytes(), 1));
invalid(fn() => F::uint32BE()->unpack('12345'));
invalid(fn() => F::decimalInteger()->unpack('42!'));
invalid(fn() => F::uint8()->unpackAll(["a", ""]));
invalid(fn() => F::listOf(F::uint8(), F::uint32BE())->unpack(pack('N', -1)));
invalid(fn() => F::listOf(F::uint8(), F::int32BE())->unpack(pack('N', -1)));
invalid(fn() => F::record([F::uint8()], F::uint8())->unpack("\x02a"));
invalid(fn() => F::record([F::uint8()])->unpack('ab'));
invalid(fn() => F::literal('AB')->unpack('Z'));

$format = F::uint8();
for ($i = 1; $i < 64; ++$i) {
    $format = F::listOf($format, 1);
}
invalid(fn() => F::listOf($format, 1));

$cell = F::lengthPrefixed(F::bytes(), F::int32BE(), nullLength: -1);
$row = F::record(['key' => $cell], F::uint16BE());
$frame = F::record([F::literal('D'), F::lengthPrefixed($row, F::int32BE(), includesPrefix: true)]);
invalid(fn() => $row->unpack(pack('nN', 1, -2)));
invalid(fn() => $cell->unpack(pack('N', -2)));
foreach ([
    'D' . pack('N', 3),
    'X' . pack('NnN', 10, 1, 0),
    'D' . pack('NnN', 10, 2, 0),
    'D' . pack('NnN', 10, 1, 1) . 'x', // byte belongs to the next frame
    'D' . pack('NnN', 11, 1, 0) . 'x', // unconsumed byte within the frame
] as $bad) {
    invalid(fn() => $frame->unpack($bad));
    $reader = new Reader($bad);
    invalid(fn() => $reader->read($frame));
    if ($reader->readBytes(strlen($bad)) !== $bad) {
        throw new Exception('Lost input after malformed frame');
    }
}
echo "OK\n";
?>
--EXPECT--
OK
