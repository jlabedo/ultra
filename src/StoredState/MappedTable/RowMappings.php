<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

final class RowMappings
{
    /** @return array<string, TableDefinition> Explicitly mapped tables keyed by stable table ID. */
    public static function tablesIn(SchemaDefinition $schema): array
    {
        $tables = [];
        foreach ($schema->tables as $table) {
            if (null === self::forTable($table)) {
                continue;
            }
            $tables[$table->id] = $table;
        }
        return $tables;
    }

    /** @internal */
    public static function forTable(TableDefinition $table): BatchedRowMapping|OptimisticRowMapping|null
    {
        $mappings = [
            ...$table->attributesOf(BatchedRowMapping::class),
            ...$table->attributesOf(OptimisticRowMapping::class),
        ];
        if (count($mappings) > 1) {
            throw new \LogicException(sprintf('Multiple row mappings for table "%s".', $table->id));
        }
        return $mappings[0] ?? null;
    }

    /** @internal */
    public static function requireMapping(TableDefinition $table): BatchedRowMapping|OptimisticRowMapping
    {
        return (
            self::forTable($table) ?? throw new \InvalidArgumentException(sprintf(
                'Table "%s" requires an explicit BatchedRowMapping or OptimisticRowMapping.',
                $table->id,
            ))
        );
    }
}
