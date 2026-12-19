<?php

declare(strict_types=1);

use Binary\Format as F;
use Binary\Reader;

if (!method_exists(F::class, 'recursive') || !extension_loaded('msgpack')) {
    throw new RuntimeException('Load ext-binary and ext-msgpack.');
}

require __DIR__ . '/timing.php';
require __DIR__ . '/messagepack-format.php';

fprintf(
    STDERR,
    "ext-msgpack %s, php_only %d, assoc %d\n",
    phpversion('msgpack'),
    ini_get('msgpack.php_only'),
    ini_get('msgpack.assoc'),
);

// Both PHP implementations handle only the tags used by the trusted fixtures below.
function readMessage(Reader $reader): mixed
{
    $tag = $reader->readUInt8();
    if ($tag <= 0x7f) {
        return $tag;
    }
    if ($tag <= 0x8f) {
        $map = [];
        for ($i = $tag & 15; $i > 0; --$i) {
            $key = readMessage($reader);
            $map[$key] = readMessage($reader);
        }
        return $map;
    }
    if ($tag <= 0x9f || $tag === 0xdc) {
        $count = $tag === 0xdc ? $reader->readUInt16BE() : $tag & 15;
        $list = [];
        for ($i = 0; $i < $count; ++$i) {
            $list[] = readMessage($reader);
        }
        return $list;
    }
    if ($tag <= 0xbf) {
        return $reader->readBytes($tag & 31);
    }
    if ($tag >= 0xe0) {
        return $tag - 256;
    }
    return match ($tag) {
        0xc0 => null,
        0xc2 => false,
        0xc3 => true,
        0xc5 => $reader->readBytes($reader->readUInt16BE()),
        0xca => $reader->readFloat32BE(),
        0xcb => $reader->readFloat64BE(),
        0xcc => $reader->readUInt8(),
        0xcd => $reader->readUInt16BE(),
        0xce => $reader->readUInt32BE(),
        0xcf => $reader->readUInt64BE(),
        0xd0 => $reader->readInt8(),
        0xd1 => $reader->readInt16BE(),
        0xd2 => $reader->readInt32BE(),
        0xd3 => $reader->readInt64BE(),
        default => throw new ValueError('Unsupported fixture tag'),
    };
}

function unpackMessage(string $wire, int &$offset): mixed
{
    $tag = ord($wire[$offset++]);
    if ($tag <= 0x7f) {
        return $tag;
    }
    if ($tag <= 0x8f) {
        $map = [];
        for ($i = $tag & 15; $i > 0; --$i) {
            $key = unpackMessage($wire, $offset);
            $map[$key] = unpackMessage($wire, $offset);
        }
        return $map;
    }
    if ($tag <= 0x9f || $tag === 0xdc) {
        $count = $tag & 15;
        if ($tag === 0xdc) {
            $count = unpack('n', $wire, $offset)[1];
            $offset += 2;
        }
        $list = [];
        for ($i = 0; $i < $count; ++$i) {
            $list[] = unpackMessage($wire, $offset);
        }
        return $list;
    }
    if ($tag <= 0xbf) {
        $bytes = substr($wire, $offset, $tag & 31);
        $offset += $tag & 31;
        return $bytes;
    }
    if ($tag >= 0xe0) {
        return $tag - 256;
    }
    $start = $offset;
    switch ($tag) {
        case 0xc0:
            return null;
        case 0xc2:
            return false;
        case 0xc3:
            return true;
        case 0xc5:
            $size = unpack('n', $wire, $offset)[1];
            $offset += 2 + $size;
            return substr($wire, $start + 2, $size);
        case 0xca:
            $offset += 4;
            return unpack('G', $wire, $start)[1];
        case 0xcb:
            $offset += 8;
            return unpack('E', $wire, $start)[1];
        case 0xcc:
            return ord($wire[$offset++]);
        case 0xcd:
            $offset += 2;
            return unpack('n', $wire, $start)[1];
        case 0xce:
            $offset += 4;
            return unpack('N', $wire, $start)[1];
        case 0xcf:
        case 0xd3:
            $offset += 8;
            return unpack('J', $wire, $start)[1];
        case 0xd0:
            return (ord($wire[$offset++]) ^ 0x80) - 0x80;
        case 0xd1:
            $offset += 2;
            return (unpack('n', $wire, $start)[1] ^ 0x8000) - 0x8000;
        case 0xd2:
            $offset += 4;
            return (unpack('N', $wire, $start)[1] ^ 0x80000000) - 0x80000000;
        default:
            throw new ValueError('Unsupported fixture tag');
    }
}

/* The same format accepts any supported scalar in any position. No knowledge
 * of the fixture length, element order or actual values is needed. */
function scalarArrays(): F
{
    $scalar = F::variant(F::uint8(), scalarCases() + [0xc5 => F::lengthPrefixed(F::bytes(), F::uint16BE())]);
    $arrays = [0xdc => F::listOf($scalar, count: F::uint16BE())];
    for ($i = 1; $i <= 15; ++$i) {
        $arrays[0x90 + $i] = F::listOf($scalar, count: $i);
    }
    return F::variant(F::uint8(), $arrays);
}

function benchmarkMessage(string $name, string $wire, mixed $expected, int $revs, ?F $format = null): void
{
    fprintf(STDERR, "%s %d bytes\n", $name, strlen($wire));
    static $recursive = messagePackFormat();
    $subjects = [
        'php' => static function () use ($wire) {
            $offset = 0;
            $value = unpackMessage($wire, $offset);
            if ($offset !== strlen($wire)) {
                throw new ValueError('Unexpected message length');
            }
            return $value;
        },
        'reader' => static function () use ($wire) {
            $reader = new Reader($wire);
            $value = readMessage($reader);
            if ($reader->remaining() !== 0) {
                throw new ValueError('Unexpected message length');
            }
            return $value;
        },
        'ext-msgpack' => static fn() => msgpack_unpack($wire),
        'recursive' => static fn() => $recursive->unpack($wire),
        'build-recursive' => static fn() => messagePackFormat()->unpack($wire),
    ];
    if ($format !== null) {
        $subjects['variant'] = static fn() => $format->unpack($wire);
        $subjects['build-variant'] = static fn() => scalarArrays()->unpack($wire);
    }
    compare($name, 1, $revs, $expected, $subjects);
}

echo "fixture\tunits\tsubject\tmedian_ns_per_unit\tp10\tp90\tsamples\n";

$event = "\x83\xa2id\x2a\xa4tags\x92\xa3php\xa5ultra\xa6active\xc3";
$value = ['id' => 42, 'tags' => ['php', 'ultra'], 'active' => true];
benchmarkMessage('event', $event, $value, 2000);
benchmarkMessage('events', "\xdc\x00\x20" . str_repeat($event, 32), array_fill(0, 32, $value), 400);

$tree = ['node' => [$value, [], ['child' => [null, true, -1, '']]], 'enabled' => false];
$wire = "\x82\xa4node\x93" . $event . "\x90\x81\xa5child\x94\xc0\xc3\xff\xa0\xa7enabled\xc2";
benchmarkMessage('tree', $wire, $tree, 1500);

$arrays = scalarArrays();
$small = range(-32, 127);
benchmarkMessage('fixints', "\xdc\x00\xa0" . pack('c*', ...$small), $small, 1200, $arrays);

$numbers = [255, 500, 100000, 5000000000, -40, -300, -100000, -5000000000, 1.25, -2.5];
$encoded = array_map(hex2bin(...), [
    'ccff',
    'cd01f4',
    'ce000186a0',
    'cf000000012a05f200',
    'd0d8',
    'd1fed4',
    'd2fffe7960',
    'd3fffffffed5fa0e00',
    'ca3fa00000',
    'cbc004000000000000',
]);
$order = array_merge(...array_fill(0, 16, array_keys($numbers)));
$random = new Random\Randomizer(new Random\Engine\Mt19937(42));
foreach (['numbers' => $order, 'shuffled' => $random->shuffleArray($order)] as $name => $indices) {
    $wire = "\xdc\x00\xa0";
    $expected = [];
    foreach ($indices as $i) {
        $wire .= $encoded[$i];
        $expected[] = $numbers[$i];
    }
    benchmarkMessage($name, $wire, $expected, 500, $arrays);
}

$blob = str_repeat("\0\xff", 2048);
benchmarkMessage('binary', "\x93\xc2\xc0\xc5\x10\x00" . $blob, [false, null, $blob], 2500, $arrays);

benchmarkMessage(
    'mixed',
    "\x98\xc0\xff\xcd\x01\xf4\xc3\xca\x3f\xa0\x00\x00\xc5\x00\x02xy\x00\xd0\xd8",
    [null, -1, 500, true, 1.25, 'xy', 0, -40],
    2500,
    $arrays,
);
