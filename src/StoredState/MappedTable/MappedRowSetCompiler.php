<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\ColumnCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ForeignKeyTiming;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** @internal Compiles the same table declaration for manual and Symfony assembly. */
final class MappedRowSetCompiler
{
    /**
     * @param array<string, class-string<ColumnCodec>> $codecServices
     */
    public static function compile(
        TableDefinition $table,
        ?SchemaDefinition $schema = null,
        array $codecServices = [],
    ): MappedRowSetMapping {
        $mapping = RowMappings::requireMapping($table);
        if (null === $mapping->key && [] === $table->primaryKey) {
            throw new \InvalidArgumentException(sprintf(
                'Mapped schema table "%s" requires a primary key or an explicit mapped key.',
                $table->id,
            ));
        }

        $columns = [];
        foreach ($table->columns as $column) {
            $codec = $column->mappingCodec();
            if (is_string($codec)) {
                $codec = $codecServices[$codec] ?? throw new \InvalidArgumentException(sprintf(
                    'Unresolved codec service "%s" for mapped column "%s.%s".',
                    $codec,
                    $table->name,
                    $column->name,
                ));
            }
            $columns[$column->name] = new MappedColumn(
                $column->nullable,
                $codec,
                $column->type->sql,
                1 === preg_match('/\bcollate\b/i', implode(' ', $column->constraints)),
                null !== $column->defaultExpression,
            );
        }

        $declared = $table->columnsById();
        $key = self::columnNames($mapping->key ?? $table->primaryKey, $declared, $table->id, 'key');
        $ownerColumns = self::columnNames($mapping->ownerColumns, $declared, $table->id, 'owner');
        $reference = null === $mapping->owner
            ? null
            : $table->foreignKeys[$mapping->owner] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown owner foreign key "%s" on schema table "%s".',
                $mapping->owner,
                $table->id,
            ));
        $owner = null;
        if (null !== $reference) {
            if (null === $schema) {
                throw new \InvalidArgumentException(sprintf(
                    'Mapped table "%s" needs its SchemaDefinition to resolve owner "%s".',
                    $table->id,
                    $reference->table,
                ));
            }
            $parent = $schema->table($reference->table);
            RowMappings::requireMapping($parent);
            if (array_values($reference->columns) !== $parent->primaryKey) {
                throw new \InvalidArgumentException(sprintf(
                    'The owner of "%s" must reference the complete primary key of "%s" in key order.',
                    $table->id,
                    $parent->id,
                ));
            }
            $owner = new MappedRowSetOwner($parent->id, $reference->physicalColumns($table, $parent));
        }

        $targets = [];
        foreach ($table->foreignKeys as $foreignKey) {
            if (
                $foreignKey->table === $table->id
                || $foreignKey === $reference
                || ForeignKeyTiming::InitiallyDeferred === $foreignKey->timing
            ) {
                continue;
            }
            $targets[$foreignKey->table] = true;
        }
        ksort($targets, SORT_STRING);

        return new MappedRowSetMapping(
            $table->name,
            $columns,
            $key,
            RowWriteMode::forMapping($mapping),
            $ownerColumns,
            $owner,
            $mapping->scope,
            array_keys($targets),
        );
    }

    /**
     * @param list<string> $ids
     * @param array<string, ColumnDefinition> $declared
     * @return list<string>
     */
    private static function columnNames(array $ids, array $declared, string $table, string $role): array
    {
        $names = [];
        foreach ($ids as $id) {
            $column = $declared[$id] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown %s column "%s" in schema table "%s".',
                $role,
                $id,
                $table,
            ));
            $names[] = $column->name;
        }

        return $names;
    }
}
