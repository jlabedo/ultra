<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSet;

/**
 * Immutable row mutation plan prepared by MappedRowSet before it reaches an adapter.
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
     * @param list<ColumnExpression> $expectedExpressions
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
        public array $expectedExpressions = [],
        public array $initialValues = [],
    ) {}

    public function writes(): bool
    {
        return self::MODE_EXPECT !== $this->mode;
    }
}
