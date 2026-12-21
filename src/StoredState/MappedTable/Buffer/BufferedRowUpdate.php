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
final class BufferedRowUpdate
{
    private ?string $expectedPresence = null;

    private bool $preserveAbsence = false;

    private ?string $mode = null;

    private ColumnWriteMode $columnMode = ColumnWriteMode::NORMAL;

    /** @var array<string, true> Required targets that a conditional write can leave unset. */
    private array $requiredOnInsert = [];

    /** @var array<string, mixed> */
    private array $expectedColumns = [];

    /** @var array<string, mixed> */
    private array $setColumns = [];

    /** @var array<string, int> */
    private array $increments = [];

    /** @var array<string, ColumnExpression> */
    private array $expressions = [];

    /** @var list<ColumnExpression> */
    private array $expectedExpressions = [];

    public function __construct(
        public readonly MappedKey $key,
        private readonly MappedRowSetMetadata $mapping,
        private bool $locallyAbsent = false,
    ) {}

    public function isDeleted(): bool
    {
        return $this->locallyAbsent || RowUpdatePlan::MODE_DELETE === $this->mode;
    }

    /** An explicit mutation can affect membership even when it reduces to a check at flush. */
    public function hasWriteIntent(): bool
    {
        return null !== $this->mode;
    }

    public function writes(): bool
    {
        return null !== $this->writeMode();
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

    public function canCreate(): bool
    {
        return $this->replacesStoredRow() || $this->insertsIfAbsent() || RowUpdatePlan::MODE_UPSERT === $this->mode;
    }

    /** A buffered update whose column values are visible only when there is a stored row. */
    public function updatesIfPresent(): bool
    {
        return RowUpdatePlan::MODE_UPDATE === $this->mode && ColumnWriteMode::IF_PRESENT === $this->columnMode;
    }

    /** Keep the insert's precondition when a separate expectation relies on its row plan. */
    public function preserveAbsenceExpectation(): void
    {
        $this->preserveAbsence = true;
    }

    /** @return array<string, mixed> */
    public function writtenColumns(): array
    {
        return $this->mapping->copyValues($this->setColumns);
    }

    /** @return array<string, int> */
    public function increments(): array
    {
        return $this->increments;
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

    public function excludeFromReconciliation(): void
    {
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->requiredOnInsert = [];
        $this->mode = null;
        $this->setColumns = [];
        $this->increments = [];
        $this->expressions = [];
        $this->locallyAbsent = true;
    }

    /**
     * Apply an observation to this candidate. Null represents absence, and an empty array observes presence alone.
     *
     * @param array<string, mixed>|null $storedValues
     * @param ?bool $observedPresence Stored presence needed to select an observed branch.
     */
    public function applyObservation(?array $storedValues, ?bool $observedPresence): void
    {
        if (null === $storedValues) {
            $this->expectAbsent();

            return;
        }

        if (false === $observedPresence) {
            $this->insert();
            $this->preserveAbsenceExpectation();

            return;
        }

        if (true === $observedPresence && RowUpdatePlan::MODE_UPSERT === $this->mode) {
            $this->mode = RowUpdatePlan::MODE_UPDATE;
            $this->expectedPresence = RowUpdatePlan::EXPECTED_PRESENT;
        }
        $this->expectPresent();
        foreach ($storedValues as $column => $value) {
            $this->expectStoredColumnValue($column, $this->mapping->normalizeValue($column, $value));
        }
    }

    /** @param array<string, mixed> $values */
    public function expectColumnValues(array $values): void
    {
        foreach ($values as $column => $value) {
            $this->expectColumnValue($column, $value);
        }
    }

    public function insertIfAbsent(): void
    {
        if ($this->isDeleted() || RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            $this->insert();
            return;
        }
        if (RowUpdatePlan::MODE_UPSERT === $this->mode || RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence) {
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
        if (null === $this->mode || RowUpdatePlan::MODE_UPDATE === $this->mode) {
            $this->materializeInsertExpressions();
            $this->mode = RowUpdatePlan::MODE_INSERT_IF_ABSENT;
        }
    }

    /** A later optional edit sees the row established by the pending insertion. */
    public function resumeUpdates(): void
    {
        if ($this->insertsIfAbsent() || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode) {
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
        if (
            $this->isDeleted()
            && (
                RowUpdatePlan::MODE_DELETE === $this->mode
                || RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence
            )
        ) {
            $this->mode = RowUpdatePlan::MODE_REPLACE;
            $this->locallyAbsent = false;

            return;
        }

        if (RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence) {
            throw new ConcurrencyException(sprintf(
                'Cannot mark table "%s", row "%s" for insert because the row is already expected to exist.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        $this->materializeInsertExpressions();
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->expectedPresence = RowUpdatePlan::EXPECTED_ABSENT;
        $this->mode = RowUpdatePlan::MODE_INSERT;
        $this->locallyAbsent = false;
    }

    public function expectAbsent(): void
    {
        if ($this->isDeleted()) {
            if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
                $this->preserveAbsenceExpectation();
            }

            return;
        }

        if ($this->writes() && !$this->updatesIfPresent()) {
            throw new ConcurrencyException(sprintf(
                'Cannot mark table "%s", row "%s" as expected absent because it is written in this unit of work.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        if (RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence) {
            throw new ConcurrencyException(sprintf(
                'Cannot mark table "%s", row "%s" as expected absent because it is already expected to exist.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        if ($this->updatesIfPresent()) {
            $this->columnMode = ColumnWriteMode::NORMAL;
            $this->requiredOnInsert = [];
            $this->mode = null;
            $this->setColumns = [];
            $this->increments = [];
            $this->expressions = [];
        }
        $this->expectedPresence = RowUpdatePlan::EXPECTED_ABSENT;
        $this->preserveAbsenceExpectation();
    }

    public function expectPresent(): void
    {
        if ($this->isDeleted()) {
            throw new ConcurrencyException(sprintf(
                'Cannot expect table "%s", row "%s" to be present because it is deleted in this unit of work.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }
        if ($this->writes() && !$this->updatesIfPresent()) {
            if (RowUpdatePlan::MODE_INSERT === $this->mode) {
                $this->preserveAbsenceExpectation();
            }

            return;
        }
        if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            throw new ConcurrencyException(sprintf(
                'Cannot expect table "%s", row "%s" to be present because it is already expected absent.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        $this->expectedPresence = RowUpdatePlan::EXPECTED_PRESENT;
    }

    /** @param array<string, mixed> $overwrittenColumns Columns supplied by a reconciliation. */
    public function assertCanUpsert(array $overwrittenColumns = []): void
    {
        if (RowUpdatePlan::MODE_UPDATE === $this->mode && RowUpdatePlan::EXPECTED_PRESENT !== $this->expectedPresence) {
            foreach (array_diff_key($this->expressions, $overwrittenColumns) as $expression) {
                $expression->value($this->key->values, creating: true);
            }
        }
    }

    /** @param array<string, mixed> $overwrittenColumns */
    public function upsert(array $overwrittenColumns = []): void
    {
        $this->assertCanUpsert($overwrittenColumns);
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->locallyAbsent = false;
        if ($this->insertsIfAbsent()) {
            // Keep the defaults on the insert side only, including during reconciliation.
            if (RowUpdatePlan::EXPECTED_PRESENT !== $this->expectedPresence) {
                foreach ($this->setColumns + $this->increments as $column => $value) {
                    $this->expressions[$column] = ColumnExpression::stored(
                        $column,
                        $this->mapping->column($column),
                    )->withInitialResult([$value]);
                }
            }
            $this->setColumns = [];
            $this->increments = [];
            $this->mode = null;
        }
        if (RowUpdatePlan::MODE_DELETE === $this->mode) {
            $this->mode = RowUpdatePlan::MODE_REPLACE;

            return;
        }

        if (RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence) {
            $this->mode ??= RowUpdatePlan::MODE_UPDATE;

            return;
        }

        if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            $this->mode ??= RowUpdatePlan::MODE_INSERT;
            if (RowUpdatePlan::MODE_UPDATE === $this->mode) {
                $this->mode = RowUpdatePlan::MODE_INSERT;
            }

            return;
        }

        $this->mode = RowUpdatePlan::MODE_UPSERT;
    }

    public function delete(bool $requirePresence = true): void
    {
        $requirePresence = $requirePresence || RowUpdatePlan::MODE_UPDATE === $this->mode && !$this->updatesIfPresent();
        $this->columnMode = ColumnWriteMode::NORMAL;
        $this->requiredOnInsert = [];
        if ($this->locallyAbsent) {
            return;
        }
        if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            // Keep the key locally absent and discard the insertion's values.
            $this->mode = null;
            $this->locallyAbsent = true;
            $this->expectedColumns = [];
            $this->expectedExpressions = [];
            $this->setColumns = [];
            $this->increments = [];
            $this->expressions = [];

            return;
        }

        if ($requirePresence && !$this->insertsIfAbsent()) {
            $this->expectedPresence ??= RowUpdatePlan::EXPECTED_PRESENT;
        }
        $this->mode = RowUpdatePlan::MODE_DELETE;
        $this->setColumns = [];
        $this->increments = [];
        $this->expressions = [];
    }

    public function expectColumnValue(string $column, mixed $value): void
    {
        if ($this->key->contains($column)) {
            if ($this->key->value($column) !== $this->mapping->keyValue($column, $value)) {
                throw new ConcurrencyException('Expected key column value differs from the mapped row key.');
            }

            $this->expectPresent();

            return;
        }

        $value = $this->mapping->normalizeValue($column, $value);
        if ($this->isDeleted()) {
            throw new ConcurrencyException(sprintf(
                'Cannot register expected column values for table "%s", row "%s" because it is deleted in this unit of work.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        if ($this->insertsIfAbsent()) {
            $this->expectStoredColumnValue($column, $value);
            return;
        }

        if (isset($this->expressions[$column])) {
            $expression = $this->expressions[$column];
            $comparison = $expression->comparedTo($value);
            $result = $comparison->value($this->key->values);
            if ([] === $result) {
                if (RowUpdatePlan::MODE_UPSERT === $this->mode) {
                    $this->mode = RowUpdatePlan::MODE_UPDATE;
                }
                $this->expectedExpressions[] = $comparison;
                $this->expectedPresence = RowUpdatePlan::EXPECTED_PRESENT;

                return;
            }

            if ([true] !== $result) {
                $this->rejectBufferedValue($column);
            }
            if ($this->updatesIfPresent()) {
                $this->expectPresent();
            }

            return;
        }

        if (array_key_exists($column, $this->setColumns) || $this->replacesStoredRow()) {
            $written = $this->setColumns[$column] ?? $this->increments[$column] ?? null;
            if (!$this->mapping->column($column)->equivalent($written, $value)) {
                $this->rejectBufferedValue($column);
            }
            if (RowUpdatePlan::MODE_INSERT === $this->mode) {
                $this->preserveAbsenceExpectation();
            } elseif ($this->updatesIfPresent()) {
                $this->expectPresent();
            }

            return;
        }

        $delta = $this->increments[$column] ?? null;
        if (null !== $delta) {
            if (
                !is_int($value)
                || $delta > 0 && $value < (PHP_INT_MIN + $delta)
                || $delta < 0 && $value > (PHP_INT_MAX + $delta)
            ) {
                throw new ConcurrencyException('The expected incremented value has no integer base value.');
            }
            $value = $this->mapping->normalizeValue($column, $value - $delta);
        }

        $this->expectStoredColumnValue($column, $value);
    }

    private function rejectBufferedValue(string $column): never
    {
        throw new ConcurrencyException(sprintf(
            'Expected value for table "%s", row "%s", column "%s" differs from the value written in this unit of work.',
            $this->mapping->table,
            (string) $this->key,
            $column,
        ));
    }

    private function expectStoredColumnValue(string $column, mixed $value): void
    {
        if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            throw new ConcurrencyException(sprintf(
                'Cannot register expected column values for table "%s", row "%s" because it is already expected to be absent.',
                $this->mapping->table,
                (string) $this->key,
            ));
        }

        $this->expectedPresence = RowUpdatePlan::EXPECTED_PRESENT;
        if (RowUpdatePlan::MODE_UPSERT === $this->mode) {
            $this->mode = RowUpdatePlan::MODE_UPDATE;
        }

        if (
            array_key_exists($column, $this->expectedColumns)
            && !$this->mapping->column($column)->equivalent($this->expectedColumns[$column], $value)
        ) {
            throw new ConcurrencyException(sprintf(
                'Conflicting expected values were registered for table "%s", row "%s", column "%s".',
                $this->mapping->table,
                (string) $this->key,
                $column,
            ));
        }

        $this->expectedColumns[$column] ??= $value;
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
            if ($this->hasWriteIntent() && !$this->isDeleted()) {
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
        if (
            $this->replacesStoredRow()
            || $this->insertsIfAbsent()
            || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
            || RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence && !$allowMissing && !$this->isDeleted()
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

        if (
            $this->replacesStoredRow()
            || $this->insertsIfAbsent()
            || ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
            || RowUpdatePlan::MODE_UPSERT === $this->mode && [] === $expression->dependencies
            || !$allowMissing && !$this->isDeleted() && RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence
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
        if (
            ColumnWriteMode::INSERT_DEFAULTS === $this->columnMode
            && RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence
        ) {
            return false;
        }
        if (
            $allowMissing
            && (
                $this->isDeleted()
                || null === $this->mode
                && RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence
            )
        ) {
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
        if (null === $this->mode) {
            $this->mode = RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence
                ? RowUpdatePlan::MODE_INSERT
                : RowUpdatePlan::MODE_UPDATE;
        }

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
        return null !== $this->expectedPresenceForFlush() || null !== $this->writeMode();
    }

    /** A write, a check-only plan, or null when nothing was registered. */
    public function toPlan(): ?RowUpdatePlan
    {
        $mode = $this->writeMode();
        $expectedPresence = $this->expectedPresenceForFlush();
        if (null === $mode && null === $expectedPresence) {
            return null;
        }

        $expected = $this->mapping->copyValues($this->expectedColumns);
        $values = null === $mode ? [] : $this->writtenColumns();
        $increments = null === $mode ? [] : $this->increments;
        if ([] !== $increments) {
            ksort($expected, SORT_STRING);
            ksort($values, SORT_STRING);
            ksort($increments, SORT_STRING);
        }

        $initialValues = RowUpdatePlan::MODE_UPSERT === $mode ? $this->initialValues() : [];
        if (null !== $mode && $this->canCreate() && [] !== $this->requiredOnInsert) {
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
            mode: $mode ?? RowUpdatePlan::MODE_EXPECT,
            expectedColumns: $expected,
            setColumns: $values,
            increments: $increments,
            allowMissing: null === $expectedPresence
            && match ($mode) {
                RowUpdatePlan::MODE_UPDATE => ColumnWriteMode::IF_PRESENT === $this->columnMode,
                RowUpdatePlan::MODE_DELETE, RowUpdatePlan::MODE_REPLACE => true,
                default => false,
            },
            expressions: $this->expressions,
            expectedExpressions: $this->expectedExpressions,
            initialValues: $initialValues,
        );
    }

    private function expectedPresenceForFlush(): ?string
    {
        if (
            null === $this->mode
            && RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence
            && !$this->preserveAbsence
        ) {
            return null;
        }

        return $this->expectedPresence;
    }

    private function writeMode(): ?string
    {
        if ($this->insertsIfAbsent() && RowUpdatePlan::EXPECTED_PRESENT === $this->expectedPresence) {
            return null;
        }

        if (
            RowUpdatePlan::MODE_UPDATE === $this->mode
            && [] === $this->increments
            && [] === $this->expressions
            && $this->updatesOnlyExpectedValues()
        ) {
            return null;
        }

        return $this->mode;
    }

    /**
     * An update that sets every column to the value it expects changes nothing: it is only a check. This keeps
     * saving an unchanged state (or unchanged collection items) from rewriting rows one statement at a time.
     */
    private function updatesOnlyExpectedValues(): bool
    {
        foreach ($this->setColumns as $column => $value) {
            if (
                !array_key_exists($column, $this->expectedColumns)
                || !$this->mapping->column($column)->equivalent($this->expectedColumns[$column], $value)
            ) {
                return false;
            }
        }

        return true;
    }
}
