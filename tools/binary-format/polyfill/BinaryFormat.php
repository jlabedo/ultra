<?php

declare(strict_types=1);

function unpack_uint32_be(string $buffer, int $offset = 0): int
{
    if ($offset < 0 || $offset > (strlen($buffer) - 4)) {
        throw new ValueError('Offset must point to four readable bytes in the buffer.');
    }

    return unpack('N', $buffer, $offset)[1];
}

/**
 * @phpstan-type Record array<array-key, null|bool|int|float|string>
 */
final readonly class BinaryFormat
{
    private const array SIZES = [
        'int16_be' => 2,
        'int32_be' => 4,
        'uint32_be' => 4,
        'int64_be' => 8,
        'float32_be' => 4,
        'float64_be' => 8,
    ];

    /** @var array<array-key, string> */
    private array $layout;
    private int $lengthWidth;
    private int $countWidth;

    /** @param array<array-key, mixed> $fields */
    public function __construct(
        array $fields,
        private string $lengthFormat = 'N',
        private ?int $nullLength = null,
        private ?string $countFormat = null,
    ) {
        $this->lengthWidth = self::width($lengthFormat);
        $this->countWidth = null === $countFormat ? 0 : self::width($countFormat);
        if (null !== $nullLength && ($nullLength < 0 || $nullLength >= (1 << (8 * $this->lengthWidth)))) {
            throw new ValueError('Invalid null length.');
        }

        $layout = [];
        foreach ($fields as $key => $type) {
            if (
                !is_string($type)
                || !(
                    isset(self::SIZES[$type])
                    || in_array($type, ['string', 'int', 'float'], true)
                    || str_starts_with($type, '=')
                )
            ) {
                throw new ValueError('Unknown field encoding.');
            }
            // Copy each spec so a reference in the caller's array cannot change the layout.
            $layout[$key] = $type;
        }
        $this->layout = $layout;
    }

    private function __clone() {}

    public function __serialize(): never
    {
        throw new Exception('Serialization of BinaryFormat is not allowed.');
    }

    public function __unserialize(array $data): never
    {
        throw new Exception('Unserialization of BinaryFormat is not allowed.');
    }

    /** @return Record */
    public function unpack(string $buffer): array
    {
        $position = 0;
        $record = $this->read($buffer, $position, strlen($buffer));
        if (null === $record || $position !== strlen($buffer)) {
            throw new ValueError('Invalid record.');
        }

        return $record;
    }

    /**
     * @param array<array-key, mixed> $buffers
     * @return list<Record>
     */
    public function unpackAll(array $buffers, int $start = 0): array
    {
        $count = count($buffers);
        if (!array_is_list($buffers) || $start < 0 || $start > $count) {
            throw new ValueError('Invalid list or offset.');
        }
        $rows = [];
        for ($i = $start; $i < $count; ++$i) {
            if (!is_string($buffers[$i])) {
                throw new ValueError("Invalid record at index {$i}.");
            }
            $rows[] = $this->unpack($buffers[$i]);
        }

        return $rows;
    }

    /** @return array{list<Record>, int} */
    public function unpackMany(
        string $buffer,
        int $limit,
        int $offset = 0,
        string $marker = '',
        ?string $sizeFormat = null,
        int $sizeIncludes = 0,
    ): array {
        $length = strlen($buffer);
        $width = null === $sizeFormat ? 0 : self::width($sizeFormat);
        $prefix = strlen($marker);
        if (
            $limit < 0
            || $offset < 0
            || $offset > $length
            || $sizeIncludes < 0
            || 0 === $width && 0 !== $sizeIncludes
            || 0 === $width && 0 === $prefix && [] === $this->layout && null === $this->countFormat
        ) {
            throw new ValueError('Invalid limit, offset or framing.');
        }

        $rows = [];
        while ($limit-- > 0 && $offset < $length) {
            if (
                $prefix > ($length - $offset)
                || 0 !== $prefix && 0 !== substr_compare($buffer, $marker, $offset, $prefix)
            ) {
                break;
            }
            $position = $offset + $prefix;
            $end = $length;
            if (null !== $sizeFormat) {
                if ($width > ($length - $position)) {
                    break;
                }
                $size = (int) unpack($sizeFormat, $buffer, $position)[1] - $sizeIncludes;
                if ($size < 0) {
                    throw new ValueError("Invalid record at byte {$offset}.");
                }
                $position += $width;
                if ($size > ($length - $position)) {
                    break;
                }
                $end = $position + $size;
            }

            $row = $this->read($buffer, $position, $end);
            if (null === $sizeFormat && null === $row) {
                break;
            }
            if (null === $row || null !== $sizeFormat && $position !== $end) {
                throw new ValueError("Invalid record at byte {$offset}.");
            }
            $rows[] = $row;
            $offset = $position;
        }

        return [$rows, $offset];
    }

    private static function width(string $format): int
    {
        return match ($format) {
            'C' => 1,
            'n', 'v' => 2,
            'N', 'V' => 4,
            default => throw new ValueError('Invalid prefix format.'),
        };
    }

    /**
     * A partial record can be retried after refilling the input buffer.
     * @return Record|null
     */
    private function read(string $buffer, int &$position, int $end): ?array
    {
        if (null !== $this->countFormat) {
            if ($this->countWidth > ($end - $position)) {
                return null;
            }
            if (unpack($this->countFormat, $buffer, $position)[1] !== count($this->layout)) {
                throw new ValueError('Unexpected field count.');
            }
            $position += $this->countWidth;
        }

        $values = [];
        foreach ($this->layout as $key => $type) {
            if ($this->lengthWidth > ($end - $position)) {
                return null;
            }
            $size = (int) unpack($this->lengthFormat, $buffer, $position)[1];
            $position += $this->lengthWidth;
            if ($size === $this->nullLength) {
                $values[$key] = null;
                continue;
            }
            if ($size > ($end - $position)) {
                return null;
            }
            if (isset(self::SIZES[$type]) && self::SIZES[$type] !== $size) {
                throw new ValueError('Invalid fixed-width field.');
            }
            $values[$key] = match ($type) {
                'string' => substr($buffer, $position, $size),
                'int' => self::integer(substr($buffer, $position, $size)),
                'float' => self::floating(substr($buffer, $position, $size)),
                'int16_be' => (unpack('n', $buffer, $position)[1] ^ 0x8000) - 0x8000,
                'int32_be' => (unpack('N', $buffer, $position)[1] ^ 0x8000_0000) - 0x8000_0000,
                'uint32_be' => unpack('N', $buffer, $position)[1],
                'int64_be' => unpack('J', $buffer, $position)[1],
                'float32_be' => unpack('G', $buffer, $position)[1],
                'float64_be' => unpack('E', $buffer, $position)[1],
                default => substr($buffer, $position, $size) === substr($type, 1),
            };
            $position += $size;
        }

        return $values;
    }

    private static function integer(string $text): int
    {
        $number = (int) $text;
        if ((string) $number === $text) {
            return $number;
        }
        if (1 !== preg_match('/\A[+-]?[0-9]+\z/', $text)) {
            throw new ValueError('Invalid decimal integer.');
        }
        $digits = ltrim($text, '+-0');
        if ('' === $digits) {
            return 0;
        }
        if (('-' === $text[0] ? '-' . $digits : $digits) !== (string) $number) {
            throw new ValueError('Decimal integer outside supported range.');
        }

        return $number;
    }

    private static function floating(string $text): float
    {
        return match ($text) {
            'NaN' => NAN,
            'Infinity' => INF,
            '-Infinity' => -INF,
            default => is_numeric($text) && rtrim($text) === $text
                ? (float) $text
                : throw new ValueError('Invalid float.'),
        };
    }
}
