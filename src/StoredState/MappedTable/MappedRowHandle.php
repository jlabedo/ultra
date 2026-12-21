<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BufferedRowUpdate;

/**
 * Fluent handle for reading, observing and buffering changes to one mapped row.
 */
final readonly class MappedRowHandle
{
    /** Reuse the canonical buffer index across chained expectations and writes. */
    private string $fingerprint;

    /** @internal Obtain through MappedRowSet::withKey(). */
    public function __construct(
        private MappedRowSet $rowSet,
        private MappedKey $key,
        private int $generation,
        private bool $allowMissingOnUpdate = false,
    ) {}

    /**
     * Reads this unit of work's view. A null projection selects all columns, and an empty list selects only the key.
     * Unknown values are omitted from the result.
     *
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    public function get(?array $columns = null): ?array
    {
        return $this->rowSet->readForHandle($this->key, $this->generation, $columns);
    }

    /**
     * Reads the same projection as get(). Observes presence or absence and the returned non-key values from storage.
     *
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    public function observe(?array $columns = null): ?array
    {
        return $this->observeProjectedColumns($columns, null);
    }

    /**
     * @internal Allows object views to hydrate additional columns outside their optimistic mapping.
     * @param list<string>|null $columns
     * @param array<string, true>|null $observedColumns
     * @return array<string, mixed>|null
     */
    public function observeProjectedColumns(?array $columns, ?array $observedColumns): ?array
    {
        return $this->rowSet->readForHandle(
            $this->key,
            $this->generation,
            $columns,
            observe: true,
            observedColumns: $observedColumns,
        );
    }

    /** @internal Check the same canonical row that will be written. */
    public function hasPendingDeletion(): bool
    {
        return $this->rowSet->hasPendingDeletion($this->fingerprint ??= $this->key->fingerprint());
    }

    private function update(bool $write = true): BufferedRowUpdate
    {
        return $this->rowSet->updateForHandle(
            $this->key,
            $this->fingerprint ??= $this->key->fingerprint(),
            $this->generation,
            $write,
        );
    }

    public function insert(): self
    {
        $this->update()->insert();

        return $this;
    }

    /**
     * Expects the row to be absent in this unit of work's view: a row deleted by this unit of work satisfies it
     * immediately, a row written by it fails immediately, otherwise the committed row must be absent at flush.
     * For a cancelled insertion, expecting its absence preserves the insert's original condition on storage.
     */
    public function expectAbsent(): self
    {
        $this->update(write: false)->expectAbsent();

        return $this;
    }

    /**
     * Expect presence in the unit-of-work view. Buffered writes establish it locally;
     * otherwise the committed row must exist at flush.
     */
    public function expectPresent(): self
    {
        $this->update(write: false)->expectPresent();

        return $this;
    }

    public function insertIfAbsent(): self
    {
        $this->update()->insertIfAbsent();

        return $this->allowMissingOnUpdate ? new self($this->rowSet, $this->key, $this->generation) : $this;
    }

    public function upsert(): self
    {
        $this->update()->upsert();

        return $this;
    }

    /** Returns a handle whose column writes can be skipped if the row is absent at flush. */
    public function updateIfPresent(): self
    {
        return new self($this->rowSet, $this->key, $this->generation, allowMissingOnUpdate: true);
    }

    public function delete(): self
    {
        $this->update()->delete();

        return $this;
    }

    /** Buffers a deletion that can be skipped if the row is absent at flush. */
    public function deleteIfPresent(): self
    {
        $this->update()->delete(requirePresence: false);

        return $this;
    }

    /**
     * Expects a column value in this unit of work's view. Local values are checked immediately. Values from
     * storage become conditions checked at flush.
     */
    public function expectColumnValue(string $column, mixed $value): self
    {
        $this->update(write: false)->expectColumnValue($column, $value);

        return $this;
    }

    /**
     * @param array<string, mixed> $expectedValues
     */
    public function expectColumnValues(array $expectedValues): self
    {
        if ([] !== $expectedValues) {
            $this->update(write: false)->expectColumnValues($expectedValues);
        }

        return $this;
    }

    private function columnUpdate(): BufferedRowUpdate
    {
        $update = $this->update();
        if ($this->allowMissingOnUpdate) {
            // The mode change and optional edit must succeed together.
            $update = clone $update;
            $update->resumeUpdates();
        }
        return $update;
    }

    private function finishColumnUpdate(BufferedRowUpdate $update, ?RowCondition $when = null): self
    {
        if ($this->allowMissingOnUpdate) {
            $this->rowSet->acceptOptionalUpdate($update);
        }
        if (null !== $when) {
            $this->rowSet->trackConditionalUpdate($update);
        }

        return $this;
    }

    public function setColumn(string $column, mixed $value, ?RowCondition $when = null): self
    {
        $update = $this->columnUpdate();
        $update->setColumn($column, $value, allowMissing: $this->allowMissingOnUpdate, when: $when);
        return $this->finishColumnUpdate($update, $when);
    }

    /** Adds a signed delta to a non-null mapped integer column outside the key. */
    public function incrementColumn(string $column, int $delta, ?RowCondition $when = null): self
    {
        $update = $this->columnUpdate();
        $update->incrementColumn($column, $delta, allowMissing: $this->allowMissingOnUpdate, when: $when);
        return $this->finishColumnUpdate($update, $when);
    }

    public function appendJsonValue(string $column, mixed $value): self
    {
        $update = $this->columnUpdate();
        $update->editJsonList($column, 'append', $value, $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }

    public function addJsonValueIfAbsent(string $column, mixed $value): self
    {
        $update = $this->columnUpdate();
        $update->editJsonList($column, 'add', $value, $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }

    public function removeJsonValue(string $column, mixed $value): self
    {
        $update = $this->columnUpdate();
        $update->editJsonList($column, 'remove', $value, $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }

    /** Merges top-level properties into an existing JSONB object. */
    public function mergeJsonObject(string $column, array|\stdClass $properties): self
    {
        $update = $this->columnUpdate();
        $update->mergeJsonObject($column, $properties, $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }

    /** Adds a signed delta to an existing integer property of a JSONB object. */
    public function incrementJsonKey(string $column, string $key, int $delta): self
    {
        $update = $this->columnUpdate();
        $update->incrementJsonKey($column, $key, $delta, $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function setColumns(array $values): self
    {
        if ([] === $values) {
            return $this;
        }
        $update = $this->columnUpdate();
        $update->setColumns($values, allowMissing: $this->allowMissingOnUpdate);
        return $this->finishColumnUpdate($update);
    }
}
