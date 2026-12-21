<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRowSetMetadata;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/**
 * Pending row changes and their composition rules.
 *
 * @internal
 */
final class OptimisticRowUpdate
{
    private ?string $expectedPresence = null;

    private bool $preservePresence = false;

    private ?string $mode = null;

    private bool $optional = false;

    /** @var array<string, mixed> */
    private array $expectedColumns = [];

    /** @var array<string, mixed> */
    private array $setColumns = [];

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
            if (!array_key_exists($column, $this->setColumns)) {
                return false;
            }
        }

        return true;
    }

    /** A buffered update whose column values are visible only when there is a stored row. */
    public function updatesIfPresent(): bool
    {
        return RowUpdatePlan::MODE_UPDATE === $this->mode && $this->optional;
    }

    /** Keep a row precondition when a separate expectation relies on it. */
    public function preservePresenceExpectation(): void
    {
        $this->preservePresence = null !== $this->expectedPresence;
    }

    /** @return array<string, mixed> */
    public function writtenColumns(): array
    {
        return $this->mapping->copyValues($this->setColumns);
    }

    /**
     * @param list<string> $projection
     * @return array<string, true>|null Null skips storage. An uncovered projection needs only its requested columns.
     */
    public function readDependencies(array $projection): ?array
    {
        return $this->covers($projection) ? null : [];
    }

    /**
     * @param array<string, mixed>|false $stored
     * @param list<string> $projection
     * @return array<string, mixed>
     */
    public function project(array|false $stored, array $projection): array
    {
        $known = $this->key->values + $this->writtenColumns();
        if (false !== $stored && !$this->replacesStoredRow()) {
            $known += $stored;
        }
        $values = [];
        foreach ($projection as $column) {
            if (!array_key_exists($column, $known)) {
                continue;
            }
            $values[$column] = $known[$column];
        }
        return $values;
    }

    /** @param array<string, mixed> $values Normalized columns of a retained row. */
    public function reconcile(array $values): void
    {
        $this->upsert();
        $this->setColumns = array_replace($this->setColumns, $values);
    }

    public function excludeFromReconciliation(): void
    {
        if (!$this->preservePresence) {
            $this->expectedPresence = null;
        }
        $this->optional = false;
        $this->mode = null;
        $this->setColumns = [];
        $this->locallyAbsent = true;
    }

    /**
     * Apply a projected observation to this candidate. Null represents absence, and an empty array observes presence alone.
     *
     * @param array<string, mixed>|null $storedValues
     */
    public function applyObservation(?array $storedValues): void
    {
        if (null === $storedValues) {
            $this->expectAbsent();

            return;
        }

        if ($this->writes()) {
            $storedValues = array_diff_key($storedValues, $this->setColumns);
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

        $this->optional = false;
        $this->expectedPresence = RowUpdatePlan::EXPECTED_ABSENT;
        $this->mode = RowUpdatePlan::MODE_INSERT;
        $this->locallyAbsent = false;
    }

    public function expectAbsent(): void
    {
        if ($this->isDeleted()) {
            if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
                $this->preservePresenceExpectation();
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
            $this->optional = false;
            $this->mode = null;
            $this->setColumns = [];
        }
        $this->expectedPresence = RowUpdatePlan::EXPECTED_ABSENT;
        $this->preservePresenceExpectation();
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
                $this->preservePresenceExpectation();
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
        $this->preservePresence = true;
    }

    public function upsert(): void
    {
        $this->optional = false;
        $this->locallyAbsent = false;
        if ($this->replacesStoredRow()) {
            return;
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
        $this->optional = false;
        if ($this->locallyAbsent) {
            return;
        }
        if (RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence) {
            // Keep the key locally absent and discard the insertion's values.
            $this->mode = null;
            $this->locallyAbsent = true;
            $this->expectedColumns = [];
            $this->setColumns = [];

            return;
        }

        if ($requirePresence) {
            $this->expectedPresence ??= RowUpdatePlan::EXPECTED_PRESENT;
        }
        $this->mode = RowUpdatePlan::MODE_DELETE;
        $this->setColumns = [];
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

        if (array_key_exists($column, $this->setColumns) || $this->replacesStoredRow()) {
            $written = $this->setColumns[$column] ?? null;
            if (!$this->mapping->column($column)->equivalent($written, $value)) {
                $this->rejectBufferedValue($column);
            }
            if (RowUpdatePlan::MODE_INSERT === $this->mode) {
                $this->preservePresenceExpectation();
            } elseif ($this->updatesIfPresent()) {
                $this->expectPresent();
            }

            return;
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
        $this->preservePresence = true;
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

    public function setColumn(string $column, mixed $value, bool $allowMissing = false): void
    {
        $value = $this->mapping->normalizeWritableValue($column, $value);
        if ($this->prepareColumnWrite($allowMissing)) {
            $this->setColumns[$column] = $value;
        }
    }

    private function prepareColumnWrite(bool $allowMissing): bool
    {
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
            $this->optional = $allowMissing;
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
        $normalized = [];
        foreach ($values as $column => $value) {
            $normalized[$column] = $this->mapping->normalizeWritableValue($column, $value);
        }
        if ([] !== $normalized && $this->prepareColumnWrite($allowMissing)) {
            $this->setColumns = array_replace($this->setColumns, $normalized);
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
        return new RowUpdatePlan(
            key: $this->key,
            expectedPresence: $expectedPresence,
            mode: $mode ?? RowUpdatePlan::MODE_EXPECT,
            expectedColumns: $expected,
            setColumns: $values,
            allowMissing: null === $expectedPresence
            && match ($mode) {
                RowUpdatePlan::MODE_UPDATE => $this->optional,
                RowUpdatePlan::MODE_DELETE, RowUpdatePlan::MODE_REPLACE => true,
                default => false,
            },
        );
    }

    private function expectedPresenceForFlush(): ?string
    {
        if (
            null === $this->mode
            && RowUpdatePlan::EXPECTED_ABSENT === $this->expectedPresence
            && !$this->preservePresence
        ) {
            return null;
        }

        return $this->expectedPresence;
    }

    private function writeMode(): ?string
    {
        if (RowUpdatePlan::MODE_UPDATE === $this->mode && $this->updatesOnlyExpectedValues()) {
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
