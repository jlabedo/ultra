--TEST--
Binary distinguishes partial reads from malformed data and keeps independent buffer boundaries
--FILE--
<?php
use Binary\{Format as F, Reader, DecodeException, IncompleteDataException};

function fails(string $class, Closure $call): void {
    try {
        $call();
    } catch (Throwable $e) {
        if ($e::class === $class) return;
        throw $e;
    }
    throw new Exception('Missing error at line ' . debug_backtrace()[0]['line']);
}
$word = F::uint16BE();
if ($word->unpackAll(['skip', "\0\1", "\0\2"], 1) !== [1,2] || $word->unpackAll([], 0) !== []) {
    throw new Exception('Unexpected batch');
}
fails(IncompleteDataException::class, fn() => $word->unpackAll(["\0", "\1\0\2"]));
fails(DecodeException::class, fn() => $word->unpack("\0\1\2"));
fails(ValueError::class, fn() => $word->unpackAll([1 => 'aa']));
fails(ValueError::class, fn() => $word->unpackAll([], -1));
fails(ValueError::class, fn() => $word->unpackAll([], 1));
fails(TypeError::class, fn() => $word->unpackAll([null]));
fails(TypeError::class, fn() => new Reader('')->read(new stdClass()));
fails(IncompleteDataException::class, fn() => new Reader('')->readUInt8());
fails(DecodeException::class, fn() => F::lengthPrefixed($word, F::uint8())->unpack("\1x"));
fails(DecodeException::class, fn() => F::uint64LE()->unpack(str_repeat("\xff",8)));
$packed = F::record([
    F::lengthPrefixed(F::bytes(), F::uint8()),
    F::lengthPrefixed(F::decimalInteger(), F::uint8()),
]);
$pair = "\3abc\2" . '42';
fails(IncompleteDataException::class, fn() => $packed->unpackAll([$pair, "\3abc\2x"]));
fails(DecodeException::class, fn() => $packed->unpackAll([$pair, "\3abc\1x"]));
fails(DecodeException::class, fn() => F::decimalInteger()->unpack('009223372036854775808'));
$tag = F::variant(F::uint8(), [0 => null]);
foreach ([
    [F::listOf($tag, 2), "\xff"],
    [F::mapOf($tag, $tag, 1), "\xff"],
    [F::mapOf(F::uint8(), $word, 2), "\1\0\1\1"],
] as [$format, $data]) {
    $reader = new Reader($data);
    fails(DecodeException::class, fn() => $reader->read($format));
    if ($reader->remaining() !== strlen($data)) throw new Exception('Consumed a bad value');
}
$f = F::record(['body' => F::lengthPrefixed(F::bytes(), F::uint8())]);
for ($i = 0; $i < 61; ++$i) $f = F::listOf($f, 1);
if ($f->pack($f->unpack("\1z")) !== "\1z") throw new Exception('Depth mismatch');
fails(ValueError::class, fn() => F::listOf($f, 1));
try {
    $word->unpackAll(["xx", "a"]);
    throw new Exception('Expected short buffer');
} catch (IncompleteDataException $e) {
    if ($e->offset !== 0 || $e->index !== 1) throw new Exception('Wrong batch position');
}
try {
    new Reader("abc", 2)->read($word);
    throw new Exception('Expected short read');
} catch (IncompleteDataException $e) {
    if ($e->offset !== 2 || $e->index !== null) throw new Exception('Wrong reader position');
}
echo "OK\n";
?>
--EXPECT--
OK
