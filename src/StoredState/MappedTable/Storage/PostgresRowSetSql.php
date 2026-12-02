<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\TextCodec;
use Ultra\Schema\Codec\UuidCodec;
use Ultra\Schema\ColumnType;

/** @internal PostgreSQL SQL fragments compiled from a row set definition. */
final readonly class PostgresRowSetSql
{
    /**
     * @param array<string, array{identifier: string, assign: string, compare: string, excluded: string, cast: ?string, canonicalKey: bool}> $columns
     * @param list<string> $keyPredicates
     * @param list<string> $ownerColumns
     * @param list<string> $ownerPredicates
     * @param list<string> $columnNames
     * @param list<string> $nonKeyColumns
     */
    public function __construct(
        public string $table,
        public array $columns,
        public array $keyPredicates,
        public string $keyPredicate,
        public string $keyList,
        public array $ownerColumns,
        public array $ownerPredicates,
        public string $ownerWhere,
        public array $columnNames,
        public array $nonKeyColumns,
        public string $rowColumns,
        public string $rowSetColumns,
        public string $absentRowLockNamespace,
    ) {}

    public static function compile(MappedRowSetMetadata $mapping): self
    {
        $quote = new PostgreSQLPlatform()->quoteSingleIdentifier(...);
        $columns = [];
        foreach ($mapping->columnNames as $column) {
            $identifier = $quote($column);
            $mapped = $mapping->columns[$column];
            $type = ColumnType::tryFrom($mapped->sqlType);
            $columns[$column] = [
                'identifier' => $identifier,
                'assign' => $identifier . ' = ?',
                'compare' => $identifier . ' IS NOT DISTINCT FROM ?',
                'excluded' => $identifier . ' = EXCLUDED.' . $identifier,
                'cast' => null === $type ? null : '?::' . $type->value,
                'canonicalKey' => match ($type) {
                    ColumnType::Int32, ColumnType::Int64 => is_a($mapped->codec, IntegerCodec::class, true),
                    ColumnType::Uuid => is_a($mapped->codec, UuidCodec::class, true),
                    // Raw column constraints can specify a collation with different equality.
                    ColumnType::Text, ColumnType::Varchar => !$mapped->hasConstraints
                        && is_a($mapped->codec, TextCodec::class, true),
                    default => false,
                },
            ];
        }

        $predicate = static fn(string $column): string => $columns[$column]['assign'];
        $keyPredicates = array_map($predicate, $mapping->keyColumns);
        $ownerPredicates = array_map($predicate, $mapping->ownerColumns);
        $identifier = static fn(string $column): string => $columns[$column]['identifier'];
        $keyList = implode(', ', array_map($identifier, $mapping->keyColumns));
        $rowSetColumns = [] === $mapping->nonKeyColumns
            ? $keyList
            : $keyList . ', ' . implode(', ', array_map($identifier, $mapping->nonKeyColumns));

        return new self(
            $quote($mapping->table),
            $columns,
            $keyPredicates,
            implode(' AND ', $keyPredicates),
            $keyList,
            $mapping->ownerColumns,
            $ownerPredicates,
            [] === $ownerPredicates ? '' : ' WHERE ' . implode(' AND ', $ownerPredicates),
            $mapping->columnNames,
            $mapping->nonKeyColumns,
            implode(', ', array_map($identifier, $mapping->columnNames)),
            $rowSetColumns,
            $mapping->table . ':row',
        );
    }
}
