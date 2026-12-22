<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\ColumnCodec;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ForeignKeyAction;
use Ultra\Schema\ForeignKeyTiming;
use Ultra\Schema\RowLevelSecurity;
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

        $indexed = array_fill_keys($table->primaryKey, true);
        foreach ($table->indexes as $index) {
            $indexed += array_fill_keys($index->columns, true);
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
                $column->defaultExpression,
                isset($indexed[$column->id]),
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
            $mapping instanceof BatchedRowMapping
            && $mapping->mergeWrites
            && self::canMergeWrites($table, [...$key, ...$mapping->scope]),
        );
    }

    /**
     * Intermediate rows may fail a constraint or change which rows a policy makes visible.
     * @param list<string> $identity Immutable physical columns, including the scope.
     */
    private static function canMergeWrites(TableDefinition $table, array $identity): bool
    {
        if (
            [] !== $table->checks
            || [] !== $table->policies
            || RowLevelSecurity::Disabled !== ($table->rowLevelSecurity ?? RowLevelSecurity::Disabled)
        ) {
            return false;
        }
        foreach ($table->indexes as $index) {
            if ($index->unique || null !== $index->rawSql || null !== $index->predicate) {
                return false;
            }
        }

        $immutable = [];
        foreach ($table->columns as $column) {
            if ([] !== $column->constraints) {
                return false;
            }
            if (in_array($column->name, $identity, true)) {
                $immutable[$column->id] = true;
            }
        }
        foreach ($table->foreignKeys as $foreignKey) {
            if ([] !== array_diff_key($foreignKey->columns, $immutable)) {
                return false;
            }
            // A cascade can remove other keys. A child kept for its SQL default can still need its parent.
            if (
                $foreignKey->table === $table->id
                && (
                    ForeignKeyAction::Cascade === $foreignKey->onDelete
                    || array_any(
                        $table->columns,
                        static fn(ColumnDefinition $column): bool => null !== $column->defaultExpression,
                    )
                )
            ) {
                return false;
            }
        }

        // An explicit mapped key can leave the table's primary key writable.
        return [] === array_diff($table->primaryKey, array_keys($immutable));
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
