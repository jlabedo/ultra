<?php

declare(strict_types=1);

namespace Binary;

function read_uint32_be(string $buffer, int $offset = 0): int {}

class DecodeException extends \UnexpectedValueException
{
    public readonly int $offset;
    public readonly ?int $index;
}

class IncompleteDataException extends DecodeException {}

/** @template-covariant T */
final class Format
{
    private function __construct() {}
    public static function uint8(): self {}
    public static function uint16BE(): self {}
    public static function uint32BE(): self {}
    public static function uint64BE(): self {}
    public static function int8(): self {}
    public static function int16BE(): self {}
    public static function int32BE(): self {}
    public static function int64BE(): self {}
    public static function float32BE(): self {}
    public static function float64BE(): self {}
    public static function uint16LE(): self {}
    public static function uint32LE(): self {}
    public static function uint64LE(): self {}
    public static function int16LE(): self {}
    public static function int32LE(): self {}
    public static function int64LE(): self {}
    public static function float32LE(): self {}
    public static function float64LE(): self {}
    /** @param array<int, self|scalar|null|array{}> $cases */
    public static function variant(Format $tag, array $cases): self {}
    public static function bytes(?int $length = null): self {}
    public static function decimalInteger(): self {}
    public static function decimalFloat(): self {}
    public static function literal(string $value): self {}
    /** @param array<array-key, self> $fields */
    public static function record(array $fields, ?Format $countPrefix = null): self {}
    public static function listOf(Format $item, Format|int $count): self {}
    public static function mapOf(Format $key, Format $value, Format|int $count): self {}
    /** @param callable(self): self $define */
    public static function recursive(callable $define): self {}
    public static function lengthPrefixed(Format $value, Format $length, ?int $nullLength = null, bool $includesPrefix = false): self {}
    public function pack(mixed $value): string {}
    /** @return T */
    public function unpack(string $buffer): mixed {}
    /**
     * @param list<string> $buffers
     * @return list<T>
     */
    public function unpackAll(array $buffers, int $start = 0): array {}
}

final class Reader
{
    public function __construct(string $buffer, int $offset = 0) {}
    public function remaining(): int {}
    public function readUInt8(): int {}
    public function readInt8(): int {}
    public function readUInt16BE(): int {}
    public function readUInt32BE(): int {}
    public function readUInt64BE(): int {}
    public function readInt16BE(): int {}
    public function readInt32BE(): int {}
    public function readInt64BE(): int {}
    public function readUInt16LE(): int {}
    public function readUInt32LE(): int {}
    public function readUInt64LE(): int {}
    public function readInt16LE(): int {}
    public function readInt32LE(): int {}
    public function readInt64LE(): int {}
    public function readFloat32BE(): float {}
    public function readFloat64BE(): float {}
    public function readFloat32LE(): float {}
    public function readFloat64LE(): float {}
    public function readBytes(int $length): string {}
    public function read(Format $format): mixed {}
}
