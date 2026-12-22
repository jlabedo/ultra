<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;

/**
 * Immutable row mutation plan prepared by a row set before it reaches an adapter.
 */
final readonly class RowUpdatePlan
{
    public const EXPECTED_PRESENT = 'present';
    public const EXPECTED_ABSENT = 'absent';

    public const MODE_UPDATE = 'update';
    public const MODE_INSERT = 'insert';
    public const MODE_DELETE = 'delete';
    public const MODE_REPLACE = 'replace';
    public const MODE_INSERT_IF_ABSENT = 'insertIfAbsent';
    public const MODE_UPSERT = 'upsert';
    /** Writes nothing: only checks the row's expected presence and columns at flush. */
    public const MODE_EXPECT = 'expect';

    /**
     * @param array<string, mixed> $expectedColumns
     * @param array<string, mixed> $setColumns
     * @param array<string, int> $increments
     * @param bool $allowMissing Whether the update or deletion of the stored row may match zero rows.
     * @param array<string, ColumnExpression> $expressions
     * @param array<string, mixed> $initialValues Insert-side results of upsert expressions.
     */
    public function __construct(
        public MappedKey $key,
        public ?string $expectedPresence,
        public string $mode,
        public array $expectedColumns,
        public array $setColumns,
        public array $increments = [],
        public bool $allowMissing = false,
        public array $expressions = [],
        public array $initialValues = [],
    ) {}

    /** @internal The insert candidate supplies this column, including an explicit SQL NULL. */
    public function supplies(string $name): bool
    {
        return (
            isset($this->increments[$name])
            || array_key_exists($name, $this->setColumns)
            || array_key_exists($name, $this->initialValues)
        );
    }

    /** @internal Keep an insertIfAbsent candidate when a subsequent write needs a conflict action. */
    public function withConflictUpdate(): self
    {
        return clone($this, [
            'mode' => self::MODE_UPSERT,
            'initialValues' => $this->setColumns + $this->increments,
            'setColumns' => [],
            'increments' => [],
        ]);
    }

    /**
     * @internal
     * @param array<string, mixed> $setColumns
     * @param array<string, int> $increments
     * @param array<string, ColumnExpression> $expressions
     * @param array<string, mixed> $initialValues
     */
    public function withOperations(array $setColumns, array $increments, array $expressions, array $initialValues): self
    {
        return clone($this, [
            'setColumns' => $setColumns,
            'increments' => $increments,
            'expressions' => $expressions,
            'initialValues' => $initialValues,
        ]);
    }

    /** @internal A public snapshot must not expose mutable values held by the journal. */
    public function detached(MappedRowSetMetadata $mapping): self
    {
        foreach ([$this->setColumns, $this->initialValues] as $values) {
            foreach ($values as $value) {
                if (!is_array($value) && !is_object($value)) {
                    continue;
                }

                return clone($this, [
                    'setColumns' => $mapping->copyValues($this->setColumns),
                    'initialValues' => $mapping->copyValues($this->initialValues),
                ]);
            }
        }

        return $this;
    }

    public function writes(): bool
    {
        return self::MODE_EXPECT !== $this->mode;
    }
}
