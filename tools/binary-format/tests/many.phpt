--TEST--
BinaryFormat reads bounded batches and leaves incomplete and unrelated frames untouched
--FILE--
<?php

function check(bool $ok): void
{
    if (!$ok) {
        throw new Exception('Failed line ' . debug_backtrace()[0]['line']);
    }
}

function invalid(Closure $operation): void
{
    try {
        $operation();
    } catch (ValueError) {
        return;
    }
    throw new Exception('Expected a ValueError');
}

$fmt = new BinaryFormat(['id' => 'int', 'name' => 'string'], 'N', 0xffffffff, 'n');
$first = pack('nN', 2, 2) . '42' . pack('N', 3) . 'Ada';
$second = pack('nN', 2, 1) . '7' . pack('N', 0xffffffff);
$raw = [$first, $second, $first, $second, $second];
$expected = $fmt->unpackAll($raw);
$frames = array_map(fn($s) => 'D' . pack('N', 4 + strlen($s)) . $s, $raw);
$wire = implode('', $frames);
$read = fn($data, $limit, $offset = 0) => $fmt->unpackMany($data, $limit, $offset, 'D', 'N', 4);
foreach ([1, 2, 3, 5, 6, PHP_INT_MAX] as $limit) {
    foreach ([true, false] as $framed) {
        $input = $framed ? $wire : implode('', $raw);
        for ($i = 0; $i <= strlen($input); ++$i) {
            $out = [];
            $pos = 0;
            foreach ([substr($input, 0, $i), $input] as $buffer) {
                do {
                    [$part, $next] = $framed ? $read($buffer, $limit, $pos) : $fmt->unpackMany($buffer, $limit, $pos);
                    check(count($part) <= $limit && $next >= $pos && $next <= strlen($buffer));
                    check(($pos === $next) === ($part === []));
                    array_push($out, ...$part);
                    $pos = $next;
                } while ($part !== []);
            }
            check($pos === strlen($input) && $out === $expected);
        }
    }
}
check($read($wire . 'C' . pack('N', 4), 10) === [$expected, strlen($wire)]);
check($read($wire, 0) === [[], 0]);
check(
    $read($wire, 2, strlen($frames[0])) === [
        array_slice($expected, 1, 2),
        strlen($frames[0] . $frames[1] . $frames[2]),
    ],
);
check($read($frames[0] . 'N' . pack('N', 4) . $frames[1], 5) === [[$expected[0]], strlen($frames[0])]);
check($read($frames[0] . 'D' . pack('N', 999), 5) === [[$expected[0]], strlen($frames[0])]);
foreach ([0, 1, 2, 3, 4, 5] as $size) {
    invalid(fn() => $read('D' . pack('N', $size) . 'x', 1));
}
invalid(fn() => $read($frames[0] . 'D' . pack('N', 5 + strlen($first)) . $first . 'x', 2));
invalid(fn() => $read($wire, -1));
invalid(fn() => $read($wire, 1, -1));
invalid(fn() => $read($wire, 1, PHP_INT_MAX));
invalid(fn() => $fmt->unpackMany($wire, 1, sizeFormat: '?'));
invalid(fn() => $fmt->unpackMany($wire, 1, sizeIncludes: 1));
invalid(fn() => new BinaryFormat([])->unpackMany('abc', 2));
$small = new BinaryFormat(['string'], 'C');
check($small->unpackMany("xx\x02\x00\x01axx\x02\x00\x01b", 2, 0, 'xx', 'v') === [[['a'], ['b']], 12]);
echo "OK\n";
?>
--EXPECT--
OK
