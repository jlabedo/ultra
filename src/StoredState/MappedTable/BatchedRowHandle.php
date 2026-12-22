<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Plan\RowUpdatePlan;

/** An address in this unit of work. Each write submits one complete instruction. */
final readonly class BatchedRowHandle
{
    /** @internal Obtain through BatchedRowSet::withKey(). */
    public function __construct(
        private BatchedRowSet $rowSet,
        private MappedKey $key,
        private int $generation,
    ) {}

    /**
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    public function get(?array $columns = null): ?array
    {
        return $this->rowSet->readForHandle($this->key, $this->generation, $columns);
    }

    /** @param array<string, mixed>|RowChanges $values */
    public function insert(array|RowChanges $values = []): void
    {
        $this->rowSet->submit($this->key, $this->generation, RowUpdatePlan::MODE_INSERT, $values);
    }

    /** @param array<string, mixed>|RowChanges $values */
    public function insertIfAbsent(array|RowChanges $values = []): void
    {
        $this->rowSet->submit($this->key, $this->generation, RowUpdatePlan::MODE_INSERT_IF_ABSENT, $values);
    }

    /**
     * @param array<string, mixed>|RowChanges $values
     * @param array<string, mixed> $onInsert Initial values used only to build the insert candidate.
     */
    public function upsert(array|RowChanges $values = [], array $onInsert = []): void
    {
        $this->rowSet->submit($this->key, $this->generation, RowUpdatePlan::MODE_UPSERT, $values, $onInsert);
    }

    /** @param array<string, mixed>|RowChanges $changes */
    public function update(array|RowChanges $changes): void
    {
        $this->rowSet->submit($this->key, $this->generation, RowUpdatePlan::MODE_UPDATE, $changes);
    }

    public function delete(): void
    {
        $this->rowSet->submit($this->key, $this->generation, RowUpdatePlan::MODE_DELETE, []);
    }
}
