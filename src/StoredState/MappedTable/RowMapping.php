<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\Schema\ForeignKeyDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** Declares a mapped row set on a schema table. */
final readonly class RowMapping
{
    /**
     * @param list<string> $scope Physical column names required alongside the mapped key.
     * @param ?string $owner Foreign key name defining a collection and its persistence dependency.
     * @param list<string> $ownerColumns Column IDs for a collection without a persistence dependency.
     * @param bool $protectAbsentKeys Allow absence checks at flush even when the key has no pending write.
     * @param list<string>|null $key Stable column IDs whose uniqueness the caller guarantees. Defaults to the primary key.
     */
    public function __construct(
        public array $scope = [],
        public ?string $owner = null,
        public array $ownerColumns = [],
        public bool $singleWriter = false,
        public bool $protectAbsentKeys = false,
        public ?array $key = null,
    ) {
        if (null !== $owner && [] !== $ownerColumns) {
            throw new \InvalidArgumentException('Choose a foreign-key owner or owner columns for a table.');
        }
    }

    /** @return array<string, TableDefinition> Mapped tables and their owners, keyed by stable table ID. */
    public static function tablesIn(SchemaDefinition $schema): array
    {
        $tables = [];
        foreach ($schema->tables as $table) {
            $mapping = self::forTable($table);
            if (null === $mapping) {
                continue;
            }

            $tables[$table->id] = $table;
            $owner = $mapping->ownerReference($table);
            if (null !== $owner) {
                $tables[$owner->table] = $schema->table($owner->table);
            }
        }

        return $tables;
    }

    /** @internal */
    public static function forTable(TableDefinition $table): ?self
    {
        $mappings = $table->attributesOf(self::class);
        if (count($mappings) > 1) {
            throw new \LogicException(sprintf('Multiple RowMapping declarations for table "%s".', $table->id));
        }

        return $mappings[0] ?? null;
    }

    /** @internal */
    public function ownerReference(TableDefinition $table): ?ForeignKeyDefinition
    {
        if (null === $this->owner) {
            return null;
        }

        return (
            $table->foreignKeys[$this->owner] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown owner foreign key "%s" on schema table "%s".',
                $this->owner,
                $table->id,
            ))
        );
    }
}
