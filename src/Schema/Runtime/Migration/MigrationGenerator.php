<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

use Ultra\Schema\Operations\DropCheck;
use Ultra\Schema\Operations\DropColumn;
use Ultra\Schema\Operations\DropFunction;
use Ultra\Schema\Operations\DropTable;
use Ultra\Schema\PostgresSqlGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\SchemaReconciler;

final readonly class MigrationGenerator
{
    private MigrationHistory $history;

    public function __construct(string $directory)
    {
        $this->history = new MigrationHistory($directory);
    }

    /** Record the current definition of an existing database without generating SQL. */
    public function initialize(SchemaDefinition $schema): string
    {
        if (null !== $this->history->head()) {
            throw new \LogicException('Migration history already exists.');
        }
        $schema->validateForeignKeys();

        return $this->history->append(null, $schema, null, null);
    }

    /** Return the new migration ID, or null when no migration is needed. */
    public function generate(
        SchemaDefinition $target,
        string $name,
        bool $allowDestructive = false,
        bool $expandOnly = false,
    ): ?string {
        if ($expandOnly && $allowDestructive) {
            throw new \InvalidArgumentException('--expand-only and --allow-destructive cannot be used together.');
        }
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name)) {
            throw new \InvalidArgumentException(
                'Use lowercase letters and digits separated by hyphens for migration names.',
            );
        }

        $head = $this->history->head();
        $current = $head->schema ?? new SchemaDefinition([]);
        if ($expandOnly) {
            $retainedTables = array_diff_key($current->tablesById(), $target->tablesById());
            $retainedFunctions = array_diff_key(
                array_column($current->functions, null, 'id'),
                array_column($target->functions, null, 'id'),
            );
            $target = new SchemaDefinition(
                [...$target->tables, ...array_values($retainedTables)],
                array_values(array_unique([...$target->requiredExtensions, ...$current->requiredExtensions])),
                [...$target->functions, ...array_values($retainedFunctions)],
            );
        }
        $operations = new SchemaReconciler()->reconcile($current, $target);
        if ([] === $operations && [] === array_diff($current->requiredExtensions, $target->requiredExtensions)) {
            return null;
        }

        if (!$allowDestructive) {
            $deletions = [];
            foreach ($operations as $operation) {
                if ($operation instanceof DropTable) {
                    $deletions[] = sprintf('  Drop table "%s"', $operation->tableName);
                } elseif ($operation instanceof DropColumn) {
                    $deletions[] = sprintf('  Drop column "%s"."%s"', $operation->tableName, $operation->columnName);
                } elseif ($operation instanceof DropCheck) {
                    $deletions[] = sprintf('  Drop check "%s"."%s"', $operation->tableName, $operation->name);
                } elseif ($operation instanceof DropFunction) {
                    $deletions[] = sprintf(
                        '  Drop function "%s"(%s)',
                        $operation->name,
                        implode(', ', $operation->argumentTypes),
                    );
                }
            }
            if ([] !== $deletions) {
                throw new \LogicException(
                    "Destructive operations require explicit approval (--allow-destructive):\n"
                        . implode("\n", $deletions),
                );
            }
        }

        $sql = [] === $operations
            ? "-- Update recorded extension requirements without changing installed extensions.\n"
            : implode("\n", new PostgresSqlGenerator()->generate($operations)) . "\n";

        return $this->history->append($head?->revision, $target, $name, $sql);
    }
}
