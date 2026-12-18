<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\ColumnCodec;
use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** @internal Compiles the same table declaration for manual and Symfony assembly. */
final class MappedRowSetCompiler
{
    /**
     * @param list<string> $scope
     * @param array<string, class-string<ColumnCodec>> $codecServices
     */
    public static function compile(
        TableDefinition $table,
        ?SchemaDefinition $schema = null,
        bool $singleWriter = false,
        array $codecServices = [],
        ?string $ownerService = null,
        array $scope = [],
    ): MappedRowSetMapping {
        if ([] === $table->primaryKey) {
            throw new \InvalidArgumentException(sprintf(
                'Mapped schema table "%s" requires a primary key.',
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
            );
        }

        $declared = $table->columnsById();
        $key = array_map(static fn(string $id): string => $declared[$id]->name, $table->primaryKey);
        $ownerColumns = array_map(
            static fn(string $id): string => (
                $declared[$id] ?? throw new \InvalidArgumentException(sprintf(
                    'Unknown owner column "%s" in schema table "%s".',
                    $id,
                    $table->id,
                ))
            )->name,
            $table->ownerColumns,
        );
        $reference = self::ownerReference($table);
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
            if (array_values($reference->columns) !== $parent->primaryKey) {
                throw new \InvalidArgumentException(sprintf(
                    'The owner of "%s" must reference the complete primary key of "%s" in key order.',
                    $table->id,
                    $parent->id,
                ));
            }
            $owner = new MappedRowSetOwner($ownerService ?? $parent->id, $reference->physicalColumns($table, $parent));
        }

        return new MappedRowSetMapping(
            $table->id,
            $table->name,
            $columns,
            $key,
            $ownerColumns,
            $owner,
            $singleWriter,
            $scope,
        );
    }

    public static function ownerReference(TableDefinition $table): ?ForeignKeyDefinition
    {
        if (null === $table->owner) {
            return null;
        }

        return (
            $table->foreignKeys[$table->owner] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown owner foreign key "%s" on schema table "%s".',
                $table->owner,
                $table->id,
            ))
        );
    }
}
