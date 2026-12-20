<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Storage;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\PostgresKey;
use Ultra\Schema\SqlType;

/** @internal PostgreSQL SQL fragments compiled from a row set definition. */
final readonly class PostgresRowSetSql
{
    /**
     * @param array<string, array{identifier: string, assign: string, compare: string, excluded: string, parameter: string}> $columns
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
        public string $conflictKey,
        public string $scopePredicate,
    ) {}

    public static function compile(MappedRowSetMetadata $mapping): self
    {
        PostgresKey::assertSupported($mapping, $mapping->keyColumns);
        $quote = new PostgreSQLPlatform()->quoteSingleIdentifier(...);
        $table = $quote($mapping->table);
        $columns = [];
        foreach ($mapping->columnNames as $column) {
            $identifier = $quote($column);
            $mapped = $mapping->columns[$column];
            // Use the base type so parameters are not rounded or truncated before comparison or assignment.
            $type = SqlType::fromSql($mapped->sqlType)->family;
            $columns[$column] = [
                'identifier' => $identifier,
                'assign' => $identifier . ' = ?',
                'compare' => $identifier . ' IS NOT DISTINCT FROM ?',
                'excluded' => $identifier . ' = EXCLUDED.' . $identifier,
                'parameter' => null === $type || $mapped->hasExplicitCollation
                    ? sprintf('COALESCE((NULL::%s).%s, ?)', $table, $identifier)
                    : '?::' . $type->value,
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
            $table,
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
            implode(', ', array_map($identifier, $mapping->unscopedKey)),
            implode(' AND ', array_map(
                static fn(string $column): string => 'mapped_target.' . $columns[$column]['excluded'],
                $mapping->scopeColumns,
            )),
        );
    }
}
