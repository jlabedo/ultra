<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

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

    /**
     * Return the new migration ID, or null when no migration is needed.
     *
     * @param list<string> $authorizations
     * @param ?\Closure(list<string>): void $reportRetained
     */
    public function generate(
        SchemaDefinition $target,
        string $name,
        bool $allowDestructive = false,
        array $authorizations = [],
        ?\Closure $reportRetained = null,
    ): ?string {
        if ($allowDestructive && [] !== $authorizations) {
            throw new \InvalidArgumentException('Use either a full contract or targeted destructive authorizations.');
        }
        if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name)) {
            throw new \InvalidArgumentException(
                'Use lowercase letters and digits separated by hyphens for migration names.',
            );
        }

        $head = $this->history->head();
        $current = $head->schema ?? new SchemaDefinition([]);
        $expansion = $allowDestructive ? null : new SchemaExpansion($authorizations);
        if (null !== $expansion) {
            $target = $expansion->target($current, $target);
        }
        $operations = new SchemaReconciler()->reconcile($current, $target);

        $protectedChecks = [];
        if ([] !== $authorizations) {
            foreach ($target->tables as $table) {
                $protectedChecks[$table->name] = array_keys($table->checks);
            }
        }
        $statements = new PostgresSqlGenerator()->generate($operations, $protectedChecks);
        $expansion?->requireAuthorizations();
        if (null !== $reportRetained && null !== $expansion && [] !== $expansion->retained) {
            $reportRetained($expansion->retained);
        }
        if ([] === $statements) {
            if ([] === array_diff($current->requiredExtensions, $target->requiredExtensions)) {
                return null;
            }
            $statements[] = '-- Update recorded extension requirements without changing installed extensions.';
        }

        return $this->history->append($head?->revision, $target, $name, implode("\n", $statements) . "\n");
    }
}
