<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\MappedTable\Buffer\DeferredObservations;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedRowHandle;
use Ultra\MappedTable\MappedRowSet;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\Postgres\Future;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal The coordinated row sets used by StateStore views. */
final readonly class StateRowSets
{
    /** @param array<string, MappedRowSet> $tables Row sets indexed by Schema table ID. */
    public function __construct(
        private array $tables,
        private ?MappedTableUnitOfWork $unitOfWork,
    ) {}

    /** @return list<string> */
    public function scopeColumns(StateMetadata $metadata): array
    {
        $table = $this->tables[$metadata->tableId] ?? null;
        return $table?->mappingForCoordination()->scopeColumns ?? [];
    }

    public function tableFor(StateMetadata $metadata): MappedRowSet
    {
        return $this->tables[$metadata->tableId];
    }

    /** @return Future<list<MappedRow>> */
    public function rowsForCollection(
        StateCollectionMetadata $collection,
        MappedKey $owner,
        bool|DeferredObservations $observe,
    ): Future {
        return $this->rowsForCollections($collection, [$owner], $observe)->then(
            static fn(array $groups): array => $groups[0],
        );
    }

    /**
     * @param array<int,MappedKey> $owners
     * @return Future<array<int,list<MappedRow>>>
     */
    public function rowsForCollections(
        StateCollectionMetadata $collection,
        array $owners,
        bool|DeferredObservations $observe,
    ): Future {
        return $this->tables[$collection->tableId]->rowsForOwners(
            $owners,
            $collection->readColumns,
            $observe ? $collection->optimisticColumnSet : null,
            $observe instanceof DeferredObservations ? $observe : null,
        );
    }

    /** @param iterable<MappedRow> $rows */
    public function expectCollection(StateCollectionMetadata $collection, MappedKey $owner, iterable $rows): void
    {
        $table = $this->tables[$collection->tableId];
        $keys = [];
        foreach ($rows as $row) {
            $keys[] = $row->key;
            $values = array_intersect_key($row->columns, $collection->optimisticColumnSet);
            if ([] !== $values) {
                $table->withKey($row->key)->expectColumnValues($values);
            }
        }
        $table->expectSameRowKeysForOwner($owner, $keys);
    }

    /** @param iterable<MappedRow> $rows */
    public function reconcileCollection(StateCollectionMetadata $collection, MappedKey $owner, iterable $rows): void
    {
        $this->tables[$collection->tableId]->reconcileForOwner($owner, $rows);
    }

    /** @param array<string, mixed> $scope */
    public function forSave(StateMetadata $metadata, MappedKey $key, array $scope): MappedRowHandle
    {
        $handle = $this->tableFor($metadata)->withKey($key, $scope);
        if ($handle->hasPendingDeletion()) {
            throw new ConcurrencyException(sprintf(
                'Cannot save state "%s", row "%s" because it is deleted in this unit of work.',
                $metadata->stateClass,
                (string) $key,
            ));
        }
        return $handle;
    }

    /** @param array<string, mixed> $scope */
    public function delete(StateMetadata $metadata, mixed $normalizedId, array $scope): void
    {
        $this->tableFor($metadata)->withKey($metadata->keyFromNormalizedId($normalizedId), $scope)->delete();
        foreach ($metadata->collections as $collection) {
            $this->reconcileCollection($collection, $collection->ownerKey($normalizedId, $scope), []);
        }
    }

    public function lock(string $tableId, MappedKey $key): void
    {
        $mapping = $this->tables[$tableId]->mappingForCoordination();
        $this->coordinator()->lockRow($mapping->table, $mapping->key($key));
    }

    /** @param callable(): mixed $query */
    public function expectQuery(callable $query, mixed $expected, ?string $name = null): void
    {
        $this->coordinator()->expectQuery($query, $expected, $name);
    }

    private function coordinator(): MappedTableUnitOfWork
    {
        return (
            $this->unitOfWork ?? throw new \LogicException(
                'Manual state-store expectations require a mapped table adapter.',
            )
        );
    }
}
