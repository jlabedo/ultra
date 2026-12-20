<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\MappedRowSetOwner;

/**
 * @internal
 * @phpstan-type Schedule array<string, array{id: string, position: int, referenced: bool}>
 */
final class RowSetDependencies
{
    /**
     * @param array<string, MappedRowSetMetadata> $mappings
     * @return Schedule Registration and flush order by physical table name.
     */
    public static function compile(array $mappings): array
    {
        ksort($mappings, SORT_STRING);

        $tables = [];
        $referenced = [];
        foreach ($mappings as $mapping) {
            if (isset($tables[$mapping->table])) {
                throw new \LogicException(sprintf(
                    'Table "%s" has more than one mapped row set definition.',
                    $mapping->table,
                ));
            }
            $tables[$mapping->table] = true;
            foreach ($mapping->foreignKeyTargets as $target) {
                $referenced[$target] = true;
            }
            if (null !== $mapping->owner) {
                $referenced[$mapping->owner->definition] = true;
            }
        }

        $order = [];
        $visiting = [];
        foreach (array_keys($mappings) as $definition) {
            self::visit($definition, $mappings, $visiting, $order);
        }

        $schedule = [];
        foreach (array_keys($order) as $position => $definition) {
            $schedule[$mappings[$definition]->table] = [
                'id' => $definition,
                'position' => $position,
                'referenced' => isset($referenced[$definition]),
            ];
        }

        return $schedule;
    }

    /**
     * @param string $definition
     * @param array<string, MappedRowSetMetadata> $mappings
     * @param array<string, true> $visiting
     * @param array<string, true> $order
     */
    private static function visit(string $definition, array $mappings, array &$visiting, array &$order): void
    {
        if (isset($order[$definition])) {
            return;
        }
        if (isset($visiting[$definition])) {
            throw new \LogicException(sprintf('Cyclic mapped row set dependency involving "%s".', $definition));
        }

        $visiting[$definition] = true;
        $mapping = $mappings[$definition];
        $owner = $mapping->owner;
        if (null !== $owner) {
            $parent = $mappings[$owner->definition] ?? throw new \LogicException(sprintf(
                'Owner definition "%s" of table "%s" is missing.',
                $owner->definition,
                $mapping->table,
            ));
            self::visit($owner->definition, $mappings, $visiting, $order);
            self::assertOwnerMapping($mapping, $owner, $parent);
        }
        foreach ($mapping->foreignKeyTargets as $target) {
            if (!isset($mappings[$target])) {
                continue;
            }
            self::visit($target, $mappings, $visiting, $order);
        }
        unset($visiting[$definition]);
        $order[$definition] = true;
    }

    private static function assertOwnerMapping(
        MappedRowSetMetadata $child,
        MappedRowSetOwner $owner,
        MappedRowSetMetadata $parent,
    ): void {
        if ($child->scopeColumns !== $parent->scopeColumns) {
            throw new \LogicException(sprintf(
                'Child "%s" must declare the same scope as owner "%s".',
                $child->table,
                $parent->table,
            ));
        }
        $columns = array_values($owner->columns);
        sort($columns, SORT_STRING);
        if ($columns !== $parent->keyColumns) {
            throw new \LogicException(sprintf(
                'The owner reference of "%s" must map the complete key of "%s".',
                $child->table,
                $parent->table,
            ));
        }
        foreach ($owner->columns as $childColumn => $parentColumn) {
            $childType = $child->column($childColumn)->keyType;
            $parentType = $parent->column($parentColumn)->keyType;
            if (null !== $childType && null !== $parentType && $childType !== $parentType) {
                throw new \LogicException(sprintf(
                    'Owner columns "%s.%s" and "%s.%s" must use the same representation.',
                    $child->table,
                    $childColumn,
                    $parent->table,
                    $parentColumn,
                ));
            }
        }
    }
}
