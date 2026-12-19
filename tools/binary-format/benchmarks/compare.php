<?php

declare(strict_types=1);

use Binary\Format;
use Binary\Reader;

use function Binary\read_uint32_be;

if (!class_exists(Reader::class, false)) {
    throw new RuntimeException('Load ext-binary.');
}

require __DIR__ . '/timing.php';
require __DIR__ . '/composition.php';

echo "fixture\tunits\tsubject\tmedian_ns_per_unit\tp10\tp90\tsamples\n";

// Each offset is a separate lookup in the same buffer, as in Wire::read().
$offsets = range(1, 156, 5);
$values = range(1000, 1031);
$buffer = implode('', array_map(static fn(int $n): string => 'D' . pack('N', $n), $values));
compare('lookup', count($offsets), 4000, array_sum($values), [
    'unpack' => static function () use ($buffer, $offsets) {
        $sum = 0;
        foreach ($offsets as $at) {
            $sum += unpack('N', $buffer, $at)[1];
        }
        return $sum;
    },
    'function' => static function () use ($buffer, $offsets) {
        $sum = 0;
        foreach ($offsets as $at) {
            $sum += read_uint32_be($buffer, $at);
        }
        return $sum;
    },
    'new-reader' => static function () use ($buffer, $offsets) {
        $sum = 0;
        foreach ($offsets as $at) {
            $sum += new Reader($buffer, $at)->readUInt32BE();
        }
        return $sum;
    },
]);

// One reader per sequence, including construction and destruction in the timing.
$uint32 = Format::uint32BE();
foreach ([2, 8, 32, 128] as $count) {
    $values = range(1, $count);
    $buffer = pack('N*', ...$values);
    compare('sequence', $count, intdiv(131072, $count), array_sum($values), [
        'unpack' => static function () use ($buffer, $count) {
            $sum = 0;
            for ($i = 0; $i < $count; ++$i) {
                $sum += unpack('N', $buffer, $i * 4)[1];
            }
            return $sum;
        },
        'unpack-all' => static fn() => array_sum(unpack('N*', $buffer)),
        'function' => static function () use ($buffer, $count) {
            $sum = 0;
            for ($i = 0; $i < $count; ++$i) {
                $sum += read_uint32_be($buffer, $i * 4);
            }
            return $sum;
        },
        'reader' => static function () use ($buffer, $count) {
            $reader = new Reader($buffer);
            $sum = 0;
            for ($i = 0; $i < $count; ++$i) {
                $sum += $reader->readUInt32BE();
            }
            return $sum;
        },
        'reader-format' => static function () use ($buffer, $count, $uint32) {
            $reader = new Reader($buffer);
            $sum = 0;
            for ($i = 0; $i < $count; ++$i) {
                $sum += $reader->read($uint32);
            }
            return $sum;
        },
    ]);
}

// Same values and null handling as DbalBench::expectedRows(), without SQL or I/O.
$fields = [
    'id' => 'int',
    'label' => 'string',
    'active' => '=t',
    'amount' => 'int',
    'price' => 'string',
    'score' => 'int',
];
$columns = rowFields(array_keys($fields));
$format = Format::record($columns, Format::uint16BE());
$numeric = Format::record(array_values($columns), Format::uint16BE());
$raw = Format::record(
    array_fill_keys(array_keys($fields), Format::lengthPrefixed(Format::bytes(), Format::int32BE(), -1)),
    Format::uint16BE(),
);
$records = $expected = [];
foreach (range(1, 32) as $i) {
    $row = [
        'id' => $i,
        'label' => "item-{$i}",
        'active' => 0 === ($i % 2),
        'amount' => $i * 1000,
        'price' => '123.450',
        'score' => 2 === $i ? null : $i,
    ];
    $expected[] = $row;
    $body = pack('n', count($row));
    foreach ($row as $value) {
        $text = is_bool($value) ? ($value ? 't' : 'f') : (string) $value;
        $body .= pack('N', null === $value ? 0xffffffff : strlen($text)) . $text;
    }
    $records[] = $body;
}

foreach ([1, 32] as $count) {
    $rows = array_slice($records, 0, $count);
    compare('rows', $count, intdiv(8192, $count), array_slice($expected, 0, $count), [
        'unpack' => static function () use ($rows, $fields) {
            $result = [];
            foreach ($rows as $row) {
                $at = 2;
                $values = [];
                foreach ($fields as $key => $type) {
                    $len = unpack('N', $row, $at)[1];
                    $at += 4;
                    if (0xffffffff === $len) {
                        $values[$key] = null;
                        continue;
                    }
                    $value = substr($row, $at, $len);
                    $at += $len;
                    $values[$key] = match ($type) {
                        'int' => (int) $value,
                        '=t' => 't' === $value,
                        default => $value,
                    };
                }
                $result[] = $values;
            }
            return $result;
        },
        'function' => static function () use ($rows, $fields) {
            $result = [];
            foreach ($rows as $row) {
                $at = 2;
                $values = [];
                foreach ($fields as $key => $type) {
                    $len = read_uint32_be($row, $at);
                    $at += 4;
                    if (0xffffffff === $len) {
                        $values[$key] = null;
                        continue;
                    }
                    $value = substr($row, $at, $len);
                    $at += $len;
                    $values[$key] = match ($type) {
                        'int' => (int) $value,
                        '=t' => 't' === $value,
                        default => $value,
                    };
                }
                $result[] = $values;
            }
            return $result;
        },
        'reader' => static function () use ($rows, $fields) {
            $result = [];
            foreach ($rows as $row) {
                $reader = new Reader($row, 2);
                $values = [];
                foreach ($fields as $key => $type) {
                    $len = $reader->readUInt32BE();
                    if (0xffffffff === $len) {
                        $values[$key] = null;
                        continue;
                    }
                    $value = $reader->readBytes($len);
                    $values[$key] = match ($type) {
                        'int' => (int) $value,
                        '=t' => 't' === $value,
                        default => $value,
                    };
                }
                $result[] = $values;
            }
            return $result;
        },
        'format-loop' => static function () use ($rows, $format) {
            $result = [];
            foreach ($rows as $row) {
                $result[] = $format->unpack($row);
            }
            return $result;
        },
        'raw-batch' => static function () use ($rows, $raw, $count) {
            $result = $raw->unpackAll($rows);
            for ($i = 0; $i < $count; ++$i) {
                $result[$i]['id'] = (int) $result[$i]['id'];
                $result[$i]['amount'] = (int) $result[$i]['amount'];
                $result[$i]['active'] = 't' === $result[$i]['active'];
                if (null !== $result[$i]['score']) {
                    $result[$i]['score'] = (int) $result[$i]['score'];
                }
            }
            return $result;
        },
        'format-batch' => static fn() => $format->unpackAll($rows),
        'compile-batch' => static fn() => Format::record($columns, Format::uint16BE())->unpackAll($rows),
    ]);
    $values = array_map(array_values(...), array_slice($expected, 0, $count));
    compare('numeric-rows', $count, intdiv(8192, $count), $values, [
        'format-loop' => static function () use ($rows, $numeric) {
            $result = [];
            foreach ($rows as $row) {
                $result[] = $numeric->unpack($row);
            }
            return $result;
        },
        'format-batch' => static fn() => $numeric->unpackAll($rows),
    ]);
}

/** @param list<array<array-key, mixed>> $expected */
function consecutive(string $name, string $data, Format $format, array $expected, array $subjects = []): void
{
    $count = count($expected);
    $subjects['reader-format'] = static function () use ($format, $data, $count) {
        $reader = new Reader($data);
        $rows = [];
        for ($i = 0; $i < $count; ++$i) {
            $rows[] = $reader->read($format);
        }
        return $rows;
    };
    $list = Format::listOf($format, $count);
    $subjects['format-list'] = static fn() => $list->unpack($data);
    compare($name, $count, 512, $expected, $subjects);
}

consecutive('joined-rows', implode('', $records), $format, $expected);
compareRows($fields, $records, $expected);
comparePaths();

// MQTT user property bodies, omitting property identifiers and UTF-8 validation.
$data = '';
$pairs = [];
foreach (range(1, 32) as $i) {
    $pair = ['key' => "sensor-{$i}", 'value' => str_repeat('x', $i)];
    $pairs[] = $pair;
    foreach ($pair as $value) {
        $data .= pack('n', strlen($value)) . $value;
    }
}
$pairFields = ['key' => 'string', 'value' => 'string'];
$string = Format::lengthPrefixed(Format::bytes(), Format::uint16BE());
$pairFormat = Format::record(array_fill_keys(array_keys($pairFields), $string));
consecutive('pairs', $data, $pairFormat, $pairs, [
    'unpack' => static function () use ($data) {
        $at = 0;
        $rows = [];
        for ($i = 0; $i < 32; ++$i) {
            $length = unpack('n', $data, $at)[1];
            $key = substr($data, $at + 2, $length);
            $at += $length + 2;
            $length = unpack('n', $data, $at)[1];
            $rows[] = ['key' => $key, 'value' => substr($data, $at + 2, $length)];
            $at += $length + 2;
        }
        return $rows;
    },
    'reader' => static function () use ($data) {
        $reader = new Reader($data);
        $rows = [];
        for ($i = 0; $i < 32; ++$i) {
            $rows[] = [
                'key' => $reader->readBytes($reader->readUInt16BE()),
                'value' => $reader->readBytes($reader->readUInt16BE()),
            ];
        }
        return $rows;
    },
]);
