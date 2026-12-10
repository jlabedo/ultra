<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;

/** @internal */
final class SchemaExpansion
{
    /** @var list<string> */
    public private(set) array $retained = [];

    /** @var array<string, true> */
    private array $pending = [];

    /** @var list<string> */
    private array $conflicts = [];

    /** @var list<string> */
    private array $missing = [];

    /** @param list<string> $authorizations */
    public function __construct(
        private readonly array $authorizations,
    ) {}

    public function target(SchemaDefinition $current, SchemaDefinition $requested): SchemaDefinition
    {
        $tables = [];
        $previous = $current->tablesById();
        foreach ($requested->tables as $table) {
            $old = $previous[$table->id] ?? null;
            unset($previous[$table->id]);
            $tables[] = null === $old ? $table : $this->expandTable($old, $table);
        }
        foreach ($previous as $table) {
            $this->retained[] = 'table:' . $table->id;
            $tables[] = $table;
        }

        $functions = $requested->functions;
        $requestedFunctions = array_column($functions, null, 'id');
        $retainedFunctions = array_diff_key(array_column($current->functions, null, 'id'), $requestedFunctions);
        foreach ($retainedFunctions as $function) {
            $this->retained[] = 'function:' . $function->id;
            $functions[] = $function;
        }
        $extensions = array_diff($current->requiredExtensions, $requested->requiredExtensions);
        foreach ($extensions as $extension) {
            $this->retained[] = 'extension:' . $extension;
        }

        foreach (array_diff($this->authorizations, array_keys($this->pending)) as $invalid) {
            throw new \InvalidArgumentException(sprintf('No pending drop or replacement matches "%s".', $invalid));
        }

        return new SchemaDefinition(
            $tables,
            [...$requested->requiredExtensions, ...array_values(array_unique($extensions))],
            $functions,
        );
    }

    public function requireAuthorizations(): void
    {
        if ([] !== $this->missing) {
            throw new ExpansionConflict($this->conflicts, $this->missing);
        }
    }

    private function expandTable(TableDefinition $current, TableDefinition $requested): TableDefinition
    {
        $columns = $requested->columns;
        $checks = $requested->checks;
        $removed = [];
        $retainedColumns = [];
        $byName = array_column($columns, null, 'name');
        $currentColumns = $current->columnsById();
        foreach (array_diff_key($currentColumns, $requested->columnsById()) as $column) {
            $selector = self::selector('column', $requested->id, $column->id);
            $replacement = $byName[$column->name] ?? null;
            $reason = $replacement instanceof ColumnDefinition
                ? sprintf(
                    'Column "%s.%s" needs SQL name "%s", still used by retained column "%s".',
                    $requested->id,
                    $replacement->id,
                    $column->name,
                    $selector,
                )
                : '';
            if ($this->allow($selector, $reason)) {
                $removed[] = $column->name;
            } else {
                $columns[] = $column;
                $retainedColumns[$column->id] = true;
            }
        }
        foreach ($current->checks as $name => $expression) {
            $selector = self::selector('check', $requested->id, $name);
            $changed = $expression !== ($checks[$name] ?? null);
            $reason = isset($requested->foreignKeys[$name])
                ? sprintf(
                    'Foreign key "%s.%s" needs the name of retained check "%s".',
                    $requested->id,
                    $name,
                    $selector,
                )
                : '';
            foreach ($removed as $columnName) {
                if (!self::mentionsColumn($expression, $columnName)) {
                    continue;
                }
                if (!$changed) {
                    throw new \LogicException(sprintf(
                        'Check "%s" still refers to column "%s" being removed. Update the check in the target definition.',
                        $selector,
                        $columnName,
                    ));
                }
                $reason = sprintf('Check "%s" refers to column "%s" being removed.', $selector, $columnName);
                break;
            }
            foreach ($requested->columns as $column) {
                $old = $currentColumns[$column->id] ?? null;
                if (null === $old || $old->name === $column->name || !self::mentionsColumn($expression, $old->name)) {
                    continue;
                }
                if (!$changed) {
                    throw new \LogicException(sprintf(
                        'Check "%s" still refers to column "%s" being renamed. Update the check in the target definition.',
                        $selector,
                        $old->name,
                    ));
                }
                $reason = sprintf('Retained check "%s" refers to column "%s" being renamed.', $selector, $old->name);
                break;
            }
            if ($changed && !$this->allow($selector, $reason)) {
                $checks[$name] = $expression;
            }
        }

        $indexes = $requested->indexes;
        foreach (array_diff_key($current->indexesById(), $requested->indexesById()) as $index) {
            if ([] === array_intersect_key($retainedColumns, array_fill_keys($index->columns, true))) {
                continue;
            }
            $this->retained[] = self::selector('index', $requested->id, $index->id);
            $indexes[] = $index;
        }

        return new TableDefinition(
            $requested->id,
            $requested->name,
            $columns,
            $indexes,
            $requested->hasExplicitName,
            $requested->primaryKey,
            $requested->foreignKeys,
            $checks,
            $requested->rowLevelSecurity,
            $requested->policies,
            $requested->owner,
            $requested->ownerColumns,
        );
    }

    private function allow(string $selector, string $reason): bool
    {
        $this->pending[$selector] = true;
        if (in_array($selector, $this->authorizations, true)) {
            return true;
        }
        if ('' !== $reason) {
            $this->conflicts[] = $reason;
            $this->missing[] = $selector;

            return true;
        }
        $this->retained[] = $selector;

        return false;
    }

    private static function selector(string $kind, string $table, string $member): string
    {
        return (
            $kind
            . ':'
            . str_replace('.', '%2E', rawurlencode($table))
            . '.'
            . str_replace('.', '%2E', rawurlencode($member))
        );
    }

    private static function mentionsColumn(string $expression, string $name): bool
    {
        // Skip single-quoted literals and distinguish quoted identifiers from folded names.
        $tokens = [];
        preg_match_all(
            '/\'(?:[^\']|\'\')*\'(*SKIP)(*F)|"(?:[^"]|"")*"|[a-z_\x80-\xff][a-z0-9_$\x80-\xff]*/i',
            $expression,
            $tokens,
        );
        foreach ($tokens[0] as $token) {
            $identifier = str_starts_with($token, '"')
                ? str_replace('""', '"', substr($token, 1, -1))
                : strtolower($token);
            if ($identifier === $name) {
                return true;
            }
        }

        return false;
    }
}
