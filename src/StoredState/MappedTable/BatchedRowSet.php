<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Buffer\BatchedRowUpdate;

final class BatchedRowSet
{
    /** @use RowSetOperations<BatchedRowUpdate> */
    use RowSetOperations {
        clear as private clearRows;
        applyReconciledRows as private publishReconciledRows;
        storedOwnerRows as private readStoredOwnerRows;
    }

    public function clear(): void
    {
        $this->clearRows();
        $this->conditionalKeys = [];
    }

    /** @var array<string, true> Keys with conditional dependencies to check at the next owner read. */
    private array $conditionalKeys = [];

    /**
     * Resolve a single-column mapped key or a complete named key through the column codecs.
     * @param array<string, mixed> $scope Physical column names and values shared by this row handle.
     */
    public function withKey(mixed $key, array $scope = []): BatchedRowHandle
    {
        $key = [] === $scope ? $this->normalizeKey($key) : $this->scopedKey($key, $this->mapping->scope($scope));

        return new BatchedRowHandle($this, $key, $this->generation);
    }

    /** @internal */
    public function updateForHandle(MappedKey $key, string $fingerprint, int $generation): BatchedRowUpdate
    {
        $this->assertHandleGeneration($generation);
        if (null !== $this->scopedWriters) {
            $this->claimWrite($key, $fingerprint);
        }

        return $this->updates[$fingerprint] ??= $this->newUpdate($key);
    }

    /** @internal Publish a validated optional edit. */
    public function acceptOptionalUpdate(BatchedRowUpdate $update): void
    {
        $this->updates[$update->key->fingerprint()] = $update;
    }

    /** @internal */
    public function trackConditionalUpdate(BatchedRowUpdate $update): void
    {
        if ([] !== $this->mapping->ownerColumns && [] !== $update->expressions()) {
            $this->conditionalKeys[$update->key->fingerprint()] = true;
        }
    }

    /**
     * Validate creation expressions before changing any of the retained rows.
     * @param array<string, MappedKey> $keys
     * @param array<string, array<string, mixed>> $columns
     */
    private function applyReconciledRows(array $keys, array $columns): void
    {
        if ([] !== $this->updates) {
            foreach ($columns as $fingerprint => $values) {
                ($this->updates[$fingerprint] ?? null)?->validateUpsert($values);
            }
        }
        $this->publishReconciledRows($keys, $columns);
    }

    private function newUpdate(MappedKey $key): BatchedRowUpdate
    {
        if ([] === $this->memberships) {
            return new BatchedRowUpdate($key, $this->mapping);
        }
        $reconciled = $this->membershipFor($key)?->reconciled;

        return new BatchedRowUpdate(
            $key,
            $this->mapping,
            locallyAbsent: null !== $reconciled && !isset($reconciled[$key->fingerprint()]),
        );
    }

    /**
     * @internal
     * @param list<string>|null $columns
     * @return array<string, mixed>|null
     */
    public function readForHandle(MappedKey $key, int $generation, ?array $columns): ?array
    {
        return $this->readKey($key, $generation, $columns);
    }

    /**
     * @param list<string> $projection
     * @return list<MappedRow>
     */
    private function storedOwnerRows(MappedKey $owner, array $projection): array
    {
        $selected = [] === $projection ? $this->mapping->keyColumns : $projection;
        if ([] !== $projection && [] !== $this->conditionalKeys) {
            $selected = $this->withDependencies($projection, $this->conditionalDependenciesForOwner(
                $owner,
                $projection,
            ));
        }

        return $this->readStoredOwnerRows($owner, $selected);
    }

    /**
     * @param list<string> $projection
     * @return array<string, true>
     */
    private function conditionalDependenciesForOwner(MappedKey $owner, array $projection): array
    {
        $dependencies = [];
        foreach ($this->conditionalKeys as $fingerprint => $_) {
            $update = $this->updates[$fingerprint];
            if ([] === $update->expressions()) {
                unset($this->conditionalKeys[$fingerprint]);
                continue;
            }
            $sources = $update->dependenciesFor($projection);
            if ([] !== $sources && $this->belongsTo($update->key, $owner)) {
                $dependencies += $sources;
            }
        }

        return $dependencies;
    }
}
