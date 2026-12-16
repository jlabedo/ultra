<?php

declare(strict_types=1);

namespace Ultra\Schema;

use Ultra\Schema\Codec\ArrayCodec;
use Ultra\Schema\Codec\BooleanCodec;
use Ultra\Schema\Codec\DateCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\JsonbCodec;
use Ultra\Schema\Codec\ScalarCodec;
use Ultra\Schema\Codec\TemporalCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\Codec\UuidCodec;

/** Converts non-null values for one mapped column. */
abstract class ColumnCodec
{
    public static function forType(SqlType $type): self
    {
        return match ($type->family) {
            ColumnType::Text => new TextCodec(),
            ColumnType::Varchar => new TextCodec($type->length, stringableKeys: false),
            ColumnType::Int32 => new IntegerCodec(int32: true),
            ColumnType::Int64 => new IntegerCodec(),
            ColumnType::Boolean => new BooleanCodec(),
            ColumnType::Uuid => new UuidCodec(),
            ColumnType::Date => new DateCodec(),
            ColumnType::Timestamp => new TemporalCodec(TemporalCodec::LOCAL_TIMESTAMP, $type->precision ?? 6),
            ColumnType::TimestampWithTimeZone => new TemporalCodec(precision: $type->precision ?? 6),
            ColumnType::TextArray => new ArrayCodec(),
            ColumnType::UuidArray => new ArrayCodec(new UuidCodec()),
            ColumnType::IntArray => new ArrayCodec(new IntegerCodec(int32: true)),
            ColumnType::Jsonb => new JsonbCodec(),
            null => new ScalarCodec(),
        };
    }

    /** Optional normalized PHP representation for consumers that validate their own mappings.
     * @return 'int'|'string'|'float'|'bool'|'array'|'JSON'|null
     */
    public static function representation(): ?string
    {
        return null;
    }

    public static function supportsKeys(): bool
    {
        return false;
    }

    /** Accept application input or an already normalized value. */
    abstract public function normalize(mixed $value): int|string|float|bool|array|\stdClass|JsonNull;

    /** Return a stable int or string for every spelling of the same database key. */
    public function key(mixed $value): int|string
    {
        $key = $this->normalize($value);

        return is_int($key) || is_string($key)
            ? $key
            : throw new \InvalidArgumentException('Mapped key values must normalize to an int or a string.');
    }

    /** Compare normalized values in the buffer and in the in-memory adapter. */
    public function equivalent(mixed $left, mixed $right): bool
    {
        return $left === $right;
    }

    /** Encode a normalized value as a SQL parameter. */
    public function encode(mixed $value): int|string|float|bool
    {
        return is_scalar($value)
            ? $value
            : throw new \InvalidArgumentException('A non-scalar column value requires explicit parameter encoding.');
    }

    /** Whether decode() returns mutable values detached from codec state and other results. */
    public function decodesDetachedValues(): bool
    {
        return false;
    }

    /** Decode a value returned by the SQL driver. */
    public function decode(mixed $value): int|string|float|bool|array|\stdClass|JsonNull
    {
        return $this->normalize($value);
    }
}
