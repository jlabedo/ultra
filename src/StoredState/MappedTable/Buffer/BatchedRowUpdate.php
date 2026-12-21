<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\ColumnExpression;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\MappedTable\RowCondition;
use Ultra\Schema\Codec\IntegerCodec;
use Ultra\Schema\Codec\JsonbCodec;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/**
 * Pending row changes and their composition rules.
 *
 * @internal
 */
final class BatchedRowUpdate
{
    /** Strict deletes and replacements require an existing row at flush. */
    private bool $requireStoredRow = false;

    /** A later upsert must still honor a cancelled strict insert. */
    private bool $cancelledInsert = false;

    private ?string $mode = null;

    private ColumnWriteMode $columnMode = ColumnWriteMode::NORMAL;

    /** @var array<string, true> Required targets that a conditional write can leave unset. */
    private array $requiredOnInsert = [];

    /** @var array<string, mixed> */
    private array $setColumns = [];

    /** @var array<string, int> */
    private array $increments = [];

    /** @var array<string, ColumnExpression> */
    private array $expressions = [];

    public function __construct(
        public readonly MappedKey $key,
        private readonly MappedRowSetMetadata $mapping,
        private bool $locallyAbsent = false,
    ) {}

    public function isDeleted(): bool
    {
        return $this->locallyAbsent || RowUpdatePlan::MODE_DELETE === $this->mode;
    }

    public function hasWriteIntent(): bool
    {
        return null !== $this->mode;
    }

    public function writes(): bool
    {
        return null !== $this->mode;
    }

    public function replacesStoredRow(): bool
    {
        return RowUpdatePlan::MODE_INSERT === $this->mode || RowUpdatePlan::MODE_REPLACE === $this->mode;
    }

    public function insertsIfAbsent(): bool
    {
        return RowUpdatePlan::MODE_INSERT_IF_ABSENT === $this->mode;
    }

    /** @param list<string> $projection */
    public function covers(array $projection): bool
    {
        if ($this->replacesStoredRow()) {
            return true;
        }
        if (!$this->writes() || $this->updatesIfPresent()) {
            return false;
        }
        foreach ($projection as $column) {
            if ($this->key->contains($column)) {
                continue;
            }
            if ($this->insertsIfAbsent()) {
                return false;
            }
            if (array_key_exists($column, $this->setColumns)) {
                continue;
            }
            if (
                !isset($this->expressions[$column])
                || [] !== $this->expressions[$column]->dependencies
                && [] === $this->expressions[$column]->value($this->key->values)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $projection
     * @return array<string, true>|null Additional source columns, or null when the buffer covers the projection.
     */
    public function readDependencies(array $projection): ?array
    {
        return $this->covers($projection) ? null : $this->dependenciesFor($projection);
    }

    public function canCreate(): bool
    {
        return $this->replacesStoredRow() || $this->insertsIfAbsent() || RowUpdatePlan::MODE_UPSERT === $this->mode;
    }

    /** A buffered update whose column values are visible only when there is a stored row. */
    public function updatesIfPresent(): bool
    {
        return RowUpdatePlan::MODE_UPDATE === $this->mode && ColumnWriteMode::IF_PRESENT === $this->columnMode;
    }

    /** @return array<string, mixed> */
    public function writtenColumns(): array
    {
        return $this->mapping->copyValues($this->setColumns);
    }

    /** @return array<string, ColumnExpression> */
    public function expressions(): array
    {
        return $this->expressions;
    }

    /**
     * @param list<string> $projection
     * @return array<string, true>
     */
    public function dependenciesFor(array $projection): array
    {
        if ([] === $this->expressions) {
            return [];
        }

        $dependencies = [];
        foreach (array_intersect_key($this->expressions, array_fill_keys($projection, true)) as $expression) {
            $dependencies += $expression->dependencies;
        }

        return $dependencies;
    }

    /**
     * @param array<string, mixed>|false $stored
     * @param list<string> $projection
     * @return array<string,mixed>
     */
    public function project(array|false $stored, array $projection): array
    {
        $key = $this->key;
        $useStored = $this->insertsIfAbsent() && false !== $stored;
        $creating = $this->canCreate() && (false === $stored || $this->replacesStoredRow());
        $stored = false === $stored || $this->replacesStoredRow() ? [] : $stored;
        $written = $useStored ? [] : $this->writtenColumns();
        $increments = $useStored ? [] : $this->increments;
        $expressions = $useStored ? [] : $this->expressions;
        $expressionInput = [] === $expressions ? [] : $key->values + $stored;
        $values = [];
        foreach ($projection as $column) {
            if (isset($key->values[$column])) {
                $values[$column] = $key->values[$column];
                continue;
            }
            if (array_key_exists($column, $written)) {
                $values[$column] = $written[$column];
            } elseif (isset($expressions[$column])) {
                $result = $expressions[$column]->value($expressionInput, creating: $creating);
                if ([] === $result) {
                    continue;
                }
                $values[$column] = $result[0];
            } elseif (array_key_exists($column, $stored)) {
                $values[$column] = isset($increments[$column])
                    ? $this->mapping->column($column)->increment($stored[$column], $increments[$column])
                    : $stored[$column];
            } elseif ($creating && isset($increments[$column])) {
                $values[$column] = $this->mapping->column($column)->increment(0, $increments[$column]);
            }
        }

        return $values;
    }

    public function excludeFromReconciliation(): void
    {
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->requiredOnInsert = [];
        $this->mode = null;
        $this->setColumns = [];
        $this->increments = [];
        $this->expressions = [];
        $this->locallyAbsent = true;
        $this->requireStoredRow = false;
        $this->cancelledInsert = false;
    }

    public function insertIfAbsent(): void
    {
        if (
            $this->cancelledInsert
            || RowUpdatePlan::MODE_DELETE === $this->mode
            || RowUpdatePlan::MODE_INSERT === $this->mode
        ) {
            $this->insert();
            return;
        }
        if (RowUpdatePlan::MODE_UPSERT === $this->mode) {
            $this->columnMode = ColumnWriteMode::INSERT_DEFAULTS;
            return;
        }
        if ($this->updatesIfPresent()) {
            // Earlier optional edits belong exclusively to the conflict branch.
            foreach (array_keys($this->setColumns + $this->increments + $this->expressions) as $column) {
                $this->expressions[$column] = $this->expressionFor($column)->withInitialResult([]);
                $this->requireInsertValueIfNeeded($column);
            }
            $this->setColumns = [];
            $this->increments = [];
            $this->mode = RowUpdatePlan::MODE_UPSERT;
            $this->columnMode = ColumnWriteMode::INSERT_DEFAULTS;
            return;
        }
        if (RowUpdatePlan::MODE_UPDATE === $this->mode || RowUpdatePlan::MODE_REPLACE === $this->mode) {
            // A required update or replacement already establishes presence. There is no insert branch.
            $this->columnMode = ColumnWriteMode::SKIP_DEFAULTS;
            return;
        }
        if (null === $this->mode) {
            // Retaining a key excluded by reconciliation also excludes it from the bulk deletion.
            $this->locallyAbsent = false;
            $this->mode = RowUpdatePlan::MODE_INSERT_IF_ABSENT;
        }
    }

    /** A later optional edit sees the row established by the pending insertion. */
    public function resumeUpdates(): void
    {
        if (ColumnWriteMode::SKIP_DEFAULTS === $this->columnMode) {
            $this->columnMode = ColumnWriteMode::NORMAL;
        } elseif ($this->insertsIfAbsent() || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode) {
            $this->upsert();
        }
    }

    /** @return array<string, mixed> */
    private function initialValues(): array
    {
        $values = [];
        foreach ($this->expressions as $column => $expression) {
            $result = $expression->value($this->key->values, creating: true);
            if ([] !== $result) {
                $values[$column] = $result[0];
            }
        }

        return $values;
    }

    private function materializeInsertExpressions(): void
    {
        if ([] !== $this->expressions) {
            $this->setColumns += $this->initialValues();
            $this->expressions = [];
        }
    }

    public function insert(): void
    {
        if (RowUpdatePlan::MODE_DELETE === $this->mode) {
            $this->mode = RowUpdatePlan::MODE_REPLACE;
            $this->locallyAbsent = false;

            return;
        }

        if ($this->requireStoredRow) {
            throw new ConcurrencyException(sprintf(
                'Cannot mark table "%s", row "%s" for insert because the row is already expected to exist.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        $this->materializeInsertExpressions();
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->cancelledInsert = false;
        $this->mode = RowUpdatePlan::MODE_INSERT;
        $this->locallyAbsent = false;
    }

    /** @param array<string, mixed> $values Normalized columns of a retained row. */
    public function reconcile(array $values): void
    {
        $this->applyUpsert();
        foreach ($values as $column => $value) {
            $this->assign($column, $value);
        }
    }

    /** @param array<string, mixed> $overwrittenColumns Columns supplied by a reconciliation. */
    public function validateUpsert(array $overwrittenColumns = []): void
    {
        if (RowUpdatePlan::MODE_UPDATE === $this->mode) {
            foreach (array_diff_key($this->expressions, $overwrittenColumns) as $expression) {
                $expression->value($this->key->values, creating: true);
            }
        }
    }

    public function upsert(): void
    {
        $this->validateUpsert();
        $this->applyUpsert();
    }

    private function applyUpsert(): void
    {
        $this->columnMode = ColumnWriteMode::NORMAL;
        if ($this->cancelledInsert) {
            $this->insert();
            return;
        }
        $this->locallyAbsent = false;
        if ($this->insertsIfAbsent()) {
            // Keep the defaults on the insert side only, including during reconciliation.
            foreach ($this->setColumns + $this->increments as $column => $value) {
                $this->expressions[$column] = ColumnExpression::stored(
                    $column,
                    $this->mapping->column($column),
                )->withInitialResult([$value]);
            }
            $this->setColumns = [];
            $this->increments = [];
            $this->mode = null;
        }
        if (RowUpdatePlan::MODE_DELETE === $this->mode) {
            $this->mode = RowUpdatePlan::MODE_REPLACE;

            return;
        }

        if (!$this->replacesStoredRow()) {
            $this->mode = RowUpdatePlan::MODE_UPSERT;
        }
    }

    public function delete(bool $requirePresence = true): void
    {
        // An optional edit followed by insertIfAbsent uses an upsert with separate insert defaults.
        if ($this->insertsIfAbsent() || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode) {
            $requirePresence = false;
        } elseif (RowUpdatePlan::MODE_UPDATE === $this->mode && !$this->updatesIfPresent()) {
            $requirePresence = true;
        }
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->requiredOnInsert = [];
        if ($this->locallyAbsent) {
            return;
        }
        if (RowUpdatePlan::MODE_INSERT === $this->mode) {
            // Keep the key locally absent and discard the insertion's values.
            $this->mode = null;
            $this->locallyAbsent = true;
            $this->cancelledInsert = true;
            $this->setColumns = [];
            $this->increments = [];
            $this->expressions = [];

            return;
        }

        if ($requirePresence) {
            $this->requireStoredRow = true;
        }
        $this->mode = RowUpdatePlan::MODE_DELETE;
        $this->setColumns = [];
        $this->increments = [];
        $this->expressions = [];
    }

    public function setColumn(
        string $column,
        mixed $value,
        bool $allowMissing = false,
        ?RowCondition $when = null,
    ): void {
        $value = $this->mapping->normalizeWritableValue($column, $value);
        if (null !== $when) {
            $this->writeExpression(
                $column,
                ColumnExpression::literal($column, $this->mapping->column($column), $value),
                $allowMissing,
                $when,
            );
            if (
                ColumnWriteMode::SKIP_DEFAULTS !== $this->columnMode
                && $this->hasWriteIntent()
                && !$this->isDeleted()
            ) {
                $this->requireInsertValueIfNeeded($column);
            }

            return;
        }

        if ($this->prepareColumnWrite($allowMissing)) {
            $this->assign($column, $value);
        }
    }

    private function requireInsertValueIfNeeded(string $column): void
    {
        $type = $this->mapping->column($column);
        if (!$type->nullable && !$type->hasDefault) {
            $this->requiredOnInsert[$column] = true;
        }
    }

    private function assign(string $column, mixed $value): void
    {
        if (ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode) {
            $this->expressions[$column] = $this->expressionFor($column)->withInitialResult([$value]);
            unset($this->setColumns[$column], $this->increments[$column]);
            return;
        }
        $this->setColumns[$column] = $value;
        unset($this->increments[$column], $this->expressions[$column]);
    }

    public function incrementColumn(
        string $column,
        int $delta,
        bool $allowMissing = false,
        ?RowCondition $when = null,
    ): void {
        if (!isset($this->mapping->incrementableColumnSet[$column])) {
            $this->mapping->column($column);
            throw new \InvalidArgumentException(sprintf(
                'Increment requires a non-null mapped integer column outside the key, got "%s.%s".',
                $this->mapping->table,
                $column,
            ));
        }
        if (
            ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
            || null !== $when
            || isset($this->expressions[$column])
        ) {
            $this->writeExpression($column, $this->expressionFor($column)->incrementedBy($delta), $allowMissing, $when);

            return;
        }

        if (ColumnWriteMode::SKIP_DEFAULTS === $this->columnMode) {
            return;
        }
        if (isset($this->setColumns[$column])) {
            $this->setColumn(
                $column,
                $this->mapping->columns[$column]->increment($this->setColumns[$column], $delta),
                $allowMissing,
            );

            return;
        }

        $sum = IntegerCodec::add($this->increments[$column] ?? 0, $delta);
        if ($this->prepareColumnWrite($allowMissing)) {
            $this->increments[$column] = $sum;
        }
    }

    /** @param 'append'|'add'|'remove' $action */
    public function editJsonList(string $column, string $action, mixed $value, bool $allowMissing): void
    {
        $expression = $this->jsonExpression($column)->withListEdit($action, $value);
        $this->writeExpression($column, $expression, $allowMissing);
    }

    public function mergeJsonObject(string $column, array|\stdClass $properties, bool $allowMissing): void
    {
        $expression = $this->jsonObjectExpression($column)->mergedWith($properties);
        $this->writeJsonExpression($column, $expression, $allowMissing);
    }

    public function incrementJsonKey(string $column, string $key, int $delta, bool $allowMissing): void
    {
        $expression = $this->jsonObjectExpression($column)->withIncrementedKey($key, $delta);
        $this->writeJsonExpression($column, $expression, $allowMissing);
    }

    private function jsonObjectExpression(string $column): ColumnExpression
    {
        $base = $this->jsonExpression($column);
        if (ColumnWriteMode::INSERT_DEFAULTS !== $this->columnMode) {
            return $base;
        }

        // A conflict-only edit cannot supply the initial object.
        $initial = $base->value($this->key->values, creating: true);
        return ColumnExpression::literal(
            $column,
            $this->mapping->column($column),
            [] === $initial ? new \stdClass() : $initial[0],
        );
    }

    private function writeJsonExpression(string $column, ColumnExpression $expression, bool $allowMissing): void
    {
        if (ColumnWriteMode::SKIP_DEFAULTS === $this->columnMode) {
            return;
        }
        if (
            $this->replacesStoredRow()
            || $this->insertsIfAbsent()
            || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
        ) {
            // A prior assignment is a literal in the expression. An unset insert column starts as an empty object.
            $result = $expression->value([$column => new \stdClass()]);
            assert([] !== $result, 'The insert supplies the base document.');
            $this->setColumn($column, $result[0], $allowMissing);

            return;
        }

        if (RowUpdatePlan::MODE_UPSERT === $this->mode) {
            $expression->value($this->key->values, creating: true);
        }
        $this->writeExpression($column, $expression, $allowMissing);
    }

    private function jsonExpression(string $column): ColumnExpression
    {
        $type = $this->mapping->column($column);
        if ('jsonb' !== $type->sqlType || !$type->codec instanceof JsonbCodec) {
            throw new \InvalidArgumentException(sprintf(
                'JSON updates require a jsonb column mapped with JsonbCodec, got "%s.%s".',
                $this->mapping->table,
                $column,
            ));
        }

        return $this->expressionFor($column);
    }

    private function expressionFor(string $column): ColumnExpression
    {
        if (isset($this->expressions[$column])) {
            return $this->expressions[$column];
        }

        $type = $this->mapping->column($column);
        if (array_key_exists($column, $this->setColumns)) {
            return ColumnExpression::literal($column, $type, $this->setColumns[$column]);
        }

        $stored = ColumnExpression::stored($column, $type);

        return isset($this->increments[$column]) ? $stored->incrementedBy($this->increments[$column]) : $stored;
    }

    private function writeExpression(
        string $column,
        ColumnExpression $expression,
        bool $allowMissing,
        ?RowCondition $when = null,
    ): void {
        if (null !== $when) {
            $condition = $when->bind($this->mapping, $this->expressionFor($when->column));
            $expression = $this->expressionFor($column)->withConditionalValue($condition, $expression);
        }

        if (ColumnWriteMode::SKIP_DEFAULTS === $this->columnMode) {
            return;
        }
        if (
            $this->replacesStoredRow()
            || $this->insertsIfAbsent()
            || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
            || RowUpdatePlan::MODE_UPSERT === $this->mode && [] === $expression->dependencies
        ) {
            $result = $expression->value($this->key->values, creating: true);
            if ([] !== $result) {
                $this->setColumn($column, $result[0], $allowMissing);
            }

            return;
        }

        if ($this->prepareColumnWrite($allowMissing)) {
            $this->expressions[$column] = $expression;
            unset($this->setColumns[$column], $this->increments[$column]);
        }
    }

    private function prepareColumnWrite(bool $allowMissing): bool
    {
        if (ColumnWriteMode::SKIP_DEFAULTS === $this->columnMode) {
            return false;
        }
        if ($allowMissing && $this->isDeleted()) {
            return false;
        }

        if ($this->isDeleted()) {
            throw new ConcurrencyException(sprintf(
                'Cannot register column updates for table "%s", row "%s" because it is already marked for delete.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        if (null === $this->mode || $this->updatesIfPresent()) {
            $this->columnMode = $allowMissing ? ColumnWriteMode::IF_PRESENT : ColumnWriteMode::NORMAL;
        }
        $this->mode ??= RowUpdatePlan::MODE_UPDATE;

        return true;
    }

    /** @param array<string, mixed> $values */
    public function setColumns(array $values, bool $allowMissing = false): void
    {
        $shouldWrite = null;
        foreach ($values as $column => $value) {
            $value = $this->mapping->normalizeWritableValue($column, $value);
            // Validate the first value before changing the row's write mode.
            $shouldWrite ??= $this->prepareColumnWrite($allowMissing);
            if ($shouldWrite) {
                $this->assign($column, $value);
            }
        }
    }

    public function hasPendingChanges(): bool
    {
        return null !== $this->mode;
    }

    public function toPlan(): ?RowUpdatePlan
    {
        $mode = $this->mode;
        if (null === $mode) {
            return null;
        }
        $expectedPresence = match (true) {
            RowUpdatePlan::MODE_INSERT === $mode => RowUpdatePlan::EXPECTED_ABSENT,
            $this->requireStoredRow => RowUpdatePlan::EXPECTED_PRESENT,
            default => null,
        };
        $values = $this->writtenColumns();
        $increments = $this->increments;
        if ([] !== $increments) {
            ksort($values, SORT_STRING);
            ksort($increments, SORT_STRING);
        }

        $initialValues = RowUpdatePlan::MODE_UPSERT === $mode ? $this->initialValues() : [];
        if ($this->canCreate() && [] !== $this->requiredOnInsert) {
            $column = array_key_first(array_diff_key($this->requiredOnInsert, $values, $increments, $initialValues));
            if (null !== $column) {
                throw new \LogicException(sprintf(
                    'Insert into "%s" requires a value for non-null column "%s" without a default.',
                    $this->mapping->table,
                    $column,
                ));
            }
        }

        return new RowUpdatePlan(
            key: $this->key,
            expectedPresence: $expectedPresence,
            mode: $mode,
            expectedColumns: [],
            setColumns: $values,
            increments: $increments,
            allowMissing: null === $expectedPresence
            && match ($mode) {
                RowUpdatePlan::MODE_UPDATE => ColumnWriteMode::IF_PRESENT === $this->columnMode,
                RowUpdatePlan::MODE_DELETE, RowUpdatePlan::MODE_REPLACE => true,
                default => false,
            },
            expressions: $this->expressions,
            initialValues: $initialValues,
        );
    }
}
