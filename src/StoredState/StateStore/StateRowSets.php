<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Psr\Container\ContainerInterface;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\OptimisticRowHandle;
use Ultra\MappedTable\OptimisticRowSet;
use Ultra\UnitOfWork\Exception\ConcurrencyException;

/** @internal The coordinated row sets used by StateStore views. */
final class StateRowSets
{
    /** @var array<string, OptimisticRowSet> */
    private array $resolved = [];

    public function __construct(
        private readonly ContainerInterface $tables,
        private readonly ?MappedTableUnitOfWork $unitOfWork,
    ) {}

    private function resolve(string $id): OptimisticRowSet
    {
        if (isset($this->resolved[$id])) {
            return $this->resolved[$id];
        }

        $rows = $this->tables->get($id);
        if (!$rows instanceof OptimisticRowSet) {
            throw new \LogicException(sprintf('Expected an OptimisticRowSet for "%s".', $id));
        }

        return $this->resolved[$id] = $rows;
    }

    /** @return list<string> */
    public function scopeColumns(StateMetadata $metadata): array
    {
        return (
            $this->tables->has($metadata->tableId)
                ? $this->tableFor($metadata)->mappingForCoordination()->scopeColumns
                : []
        );
    }

    public function tableFor(StateMetadata $metadata): OptimisticRowSet
    {
        return $this->resolve($metadata->tableId);
    }

    /** @return list<MappedRow> */
    public function rowsForCollection(StateCollectionMetadata $collection, MappedKey $owner, bool $observe): array
    {
        $table = $this->resolve($collection->tableId);
        return $observe
            ? $table->observeProjectedRowsForOwner($owner, $collection->readColumns, $collection->optimisticColumnSet)
            : $table->rowsForOwner($owner, $collection->readColumns);
    }

    /** @param iterable<MappedRow> $rows */
    public function expectCollection(StateCollectionMetadata $collection, MappedKey $owner, iterable $rows): void
    {
        $table = $this->resolve($collection->tableId);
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
        $this->resolve($collection->tableId)->reconcileForOwner($owner, $rows);
    }

    /** @param array<string, mixed> $scope */
    public function forSave(StateMetadata $metadata, MappedKey $key, array $scope): OptimisticRowHandle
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
    public function delete(
        StateMetadata $metadata,
        mixed $normalizedId,
        array $scope,
        bool $requirePresence = true,
    ): void {
        $row = $this->tableFor($metadata)->withKey($metadata->keyFromNormalizedId($normalizedId), $scope);
        if ($requirePresence) {
            $row->delete();
        } else {
            $row->deleteIfPresent();
        }
        foreach ($metadata->collections as $collection) {
            $this->reconcileCollection($collection, $collection->ownerKey($normalizedId, $scope), []);
        }
    }

    public function lock(string $tableId, MappedKey $key): void
    {
        $mapping = $this->resolve($tableId)->mappingForCoordination();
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
