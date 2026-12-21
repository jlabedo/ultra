<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Guard;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\Schema\Codec\IntegerCodec;

/** @internal A dependency on one compiled row set. */
final readonly class QueryGuardRule
{
    /** @param array<string, true>|null $watchedColumns */
    public function __construct(
        public string $name,
        public string $valueColumn,
        public bool $valueInKey,
        public bool $valueInOwner,
        public ?array $watchedColumns,
    ) {}

    /** @return iterable<array{value: string, key: MappedKey}> */
    public function affectedValues(RowSetUpdatePlan $plan, MappedRowSetMetadata $mapping): iterable
    {
        foreach ($plan->rowUpdates as $row) {
            if (!$row->writes() || !$this->affectsQuery($row)) {
                continue;
            }

            foreach ($this->rowValues($row, $mapping) as $value) {
                yield ['value' => $value, 'key' => $row->key];
            }
        }
        foreach ($plan->memberships as $membership) {
            if (null === $membership->retainedRowKeys) {
                continue;
            }
            if (null === $membership->owner || !$this->valueInOwner) {
                throw new \LogicException(sprintf(
                    'Query guard "%s" requires reconciliation to fix its value column "%s" in the owner key.',
                    $this->name,
                    $this->valueColumn,
                ));
            }

            yield ['value' => (string) $membership->owner->value($this->valueColumn), 'key' => $membership->owner];
        }
    }

    private function affectsQuery(RowUpdatePlan $row): bool
    {
        $watched = $this->watchedColumns;
        if (null === $watched || RowUpdatePlan::MODE_UPDATE !== $row->mode) {
            return true;
        }

        foreach ($row->setColumns as $column => $value) {
            if (
                isset($watched[$column])
                && (!array_key_exists($column, $row->expectedColumns) || $row->expectedColumns[$column] !== $value)
            ) {
                return true;
            }
        }

        return (
            [] !== array_intersect_key($row->increments, $watched)
            || [] !== array_intersect_key($row->expressions, $watched)
        );
    }

    /** @return iterable<string> */
    private function rowValues(RowUpdatePlan $row, MappedRowSetMetadata $mapping): iterable
    {
        if ($this->valueInKey) {
            yield (string) $row->key->value($this->valueColumn);

            return;
        }

        $column = $this->valueColumn;
        $before = null;
        if (RowUpdatePlan::MODE_INSERT !== $row->mode && RowUpdatePlan::MODE_INSERT_IF_ABSENT !== $row->mode) {
            $before = $row->expectedColumns[$column] ?? null;
            if (RowUpdatePlan::MODE_UPSERT === $row->mode || null === $before) {
                throw new \LogicException(sprintf(
                    'Query guard "%s" requires an expectation on "%s" before changing an existing row, or an explicit insert.',
                    $this->name,
                    $column,
                ));
            }

            yield $this->lockValue($mapping, $before);
        }

        if (RowUpdatePlan::MODE_DELETE !== $row->mode) {
            $createsRow = RowUpdatePlan::MODE_INSERT === $row->mode || RowUpdatePlan::MODE_REPLACE === $row->mode;
            $after = $this->valueAfterWrite($row, $column, $createsRow ? null : $before);
            if (null === $before || $before !== $after) {
                yield $this->lockValue($mapping, $after);
            }
        }
    }

    private function valueAfterWrite(RowUpdatePlan $row, string $column, mixed $before): mixed
    {
        if (isset($row->expressions[$column])) {
            $value = $row->expressions[$column]->value($row->key->values + $row->expectedColumns);
            if ([] === $value) {
                throw new \LogicException(sprintf(
                    'Query guard "%s" requires expectations on the columns used to compute "%s".',
                    $this->name,
                    $column,
                ));
            }

            return $value[0];
        }

        return isset($row->increments[$column])
            ? IntegerCodec::add($before ?? 0, $row->increments[$column])
            : $row->setColumns[$column] ?? $before;
    }

    public function lockValue(MappedRowSetMetadata $mapping, mixed $value): string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new \LogicException(sprintf(
                'Query guard "%s" needs an int or string for its value column "%s".',
                $this->name,
                $this->valueColumn,
            ));
        }

        $column = $mapping->column($this->valueColumn);
        if (!$column->codec::supportsKeys()) {
            return (string) $value;
        }

        return (string) $column->key('string' === $column->type ? (string) $value : $value);
    }
}
