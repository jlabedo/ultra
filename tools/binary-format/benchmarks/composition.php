<?php

declare(strict_types=1);

use Binary\Format as F;
use Binary\Reader;

/** @param list<string> $names
 * @return array<string, F>
 */
function rowFields(array $names): array
{
    $length = F::int32BE();
    $cell = static fn(F $value) => F::lengthPrefixed($value, $length, nullLength: -1);
    $int = $cell(F::decimalInteger());
    $bytes = $cell(F::bytes());
    $active = $cell(F::variant(F::uint8(), [0x74 => true, 0x66 => false]));

    return array_combine($names, [$int, $bytes, $active, $int, $bytes, $int]);
}

/**
 * @param array<string, string> $fields
 * @param list<string> $records
 * @param list<array<string, mixed>> $expected
 */
function compareRows(array $fields, array $records, array $expected): void
{
    $format = F::record(rowFields(array_keys($fields)), countPrefix: F::uint16BE());
    $frames = implode('', array_map(static fn(string $row) => 'D' . pack('N', 4 + strlen($row)) . $row, $records));
    $frame = F::record([
        'type' => F::literal('D'),
        'row' => F::lengthPrefixed($format, F::int32BE(), includesPrefix: true),
    ]);
    $messages = array_map(static fn(array $row) => ['type' => 'D', 'row' => $row], $expected);
    $n = count($messages);
    $list = F::listOf($frame, $n);
    compare('frames', $n, 512, $messages, [
        'reader' => static function () use ($frames, $n, $frame) {
            $reader = new Reader($frames);
            $result = [];
            for ($i = 0; $i < $n; ++$i) {
                $result[] = $reader->read($frame);
            }
            return $result;
        },
        'composed' => static fn() => $list->unpack($frames),
    ]);
}

function comparePaths(): void
{
    $point = F::record(['x' => F::uint32BE(), 'y' => F::uint32BE()]);
    $path = F::record([
        'id' => F::uint16BE(),
        'points' => F::listOf($point, count: F::uint16BE()),
    ]);
    $drawing = F::listOf($path, count: F::uint16BE());
    $wire = pack('n', 32);
    $paths = [];
    for ($i = 0; $i < 32; ++$i) {
        $points = [];
        $wire .= pack('nn', $i, $i % 9);
        for ($j = 0; $j < ($i % 9); ++$j) {
            $points[] = ['x' => $i, 'y' => $j];
            $wire .= pack('NN', $i, $j);
        }
        $paths[] = ['id' => $i, 'points' => $points];
    }

    compare('pack-paths', 32, 256, $wire, [
        'format' => static fn() => $drawing->pack($paths),
        'php' => static function () use ($paths) {
            $bytes = pack('n', count($paths));
            foreach ($paths as $path) {
                $bytes .= pack('nn', $path['id'], count($path['points']));
                foreach ($path['points'] as $point) {
                    $bytes .= pack('NN', $point['x'], $point['y']);
                }
            }
            return $bytes;
        },
    ]);
    compare('paths', 32, 256, $paths, [
        'unpack' => static function () use ($wire) {
            $count = unpack('n', $wire)[1];
            $pos = 2;
            $result = [];
            for ($i = 0; $i < $count; ++$i) {
                [1 => $id, 2 => $size] = unpack('n2', $wire, $pos);
                $pos += 4;
                $points = [];
                for ($j = 0; $j < $size; ++$j) {
                    $points[] = unpack('Nx/Ny', $wire, $pos);
                    $pos += 8;
                }
                $result[] = ['id' => $id, 'points' => $points];
            }
            return $result;
        },
        'reader' => static function () use ($wire) {
            $reader = new Reader($wire);
            $count = $reader->readUInt16BE();
            $result = [];
            for ($i = 0; $i < $count; ++$i) {
                $id = $reader->readUInt16BE();
                $size = $reader->readUInt16BE();
                $points = [];
                for ($j = 0; $j < $size; ++$j) {
                    $points[] = ['x' => $reader->readUInt32BE(), 'y' => $reader->readUInt32BE()];
                }
                $result[] = ['id' => $id, 'points' => $points];
            }
            return $result;
        },
        'composed' => static fn() => $drawing->unpack($wire),
    ]);
}
