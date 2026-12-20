<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\Codec\DateCodec;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\Codec\UuidCodec;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SqlType;

/** @internal Validates that PostgreSQL uses the same primary-key identity as the buffer. */
final class PostgresKey
{
    /** @param list<string> $keyColumns */
    public static function assertSupported(MappedRowSetMetadata $mapping, array $keyColumns): void
    {
        foreach ($keyColumns as $name) {
            $column = $mapping->column($name);
            $type = SqlType::fromSql($column->sqlType);
            $address = $mapping->table . '.' . $name;
            $defaultCodec = match ($type->family) {
                ColumnType::Int32, ColumnType::Int64 => IntegerCodec::class,
                ColumnType::Uuid => UuidCodec::class,
                ColumnType::Date => DateCodec::class,
                ColumnType::Text, ColumnType::Varchar => TextCodec::class,
                default => throw new \InvalidArgumentException(sprintf(
                    'Cannot guarantee PostgreSQL key identity for "%s" with SQL type "%s". Use an integer, bigint, UUID, date, text or varchar primary key.',
                    $address,
                    $type->sql,
                )),
            };
            if (!is_a($column->codec, $defaultCodec, true)) {
                $codec = is_string($column->codec) ? $column->codec : $column->codec::class;
                throw new \InvalidArgumentException(sprintf(
                    'Cannot guarantee PostgreSQL key identity for "%s": "%s" uses %s. Remove codec: to use the default %s.',
                    $address,
                    $type->sql,
                    $codec,
                    $defaultCodec,
                ));
            }
            if (TextCodec::class === $defaultCodec && $column->hasExplicitCollation) {
                throw new \InvalidArgumentException(sprintf(
                    'Cannot guarantee PostgreSQL key identity for "%s" with an explicit collation. Use the database default collation for this column or use a UUID primary key.',
                    $address,
                ));
            }
            if (
                ColumnType::Int32 === $type->family
                && $column->codec instanceof IntegerCodec
                && !$column->codec->int32
            ) {
                throw new \InvalidArgumentException(sprintf(
                    'PostgreSQL key "%s" requires the integer range. Remove codec: or configure IntegerCodec(int32: true).',
                    $address,
                ));
            }
            if (
                null !== $type->length
                && $column->codec instanceof TextCodec
                && (null === $column->codec->maxLength || $column->codec->maxLength > $type->length)
            ) {
                throw new \InvalidArgumentException(sprintf(
                    'PostgreSQL key "%s" has type "%s". Remove codec: or configure TextCodec(maxLength: %d).',
                    $address,
                    $type->sql,
                    $type->length,
                ));
            }
        }
    }
}
