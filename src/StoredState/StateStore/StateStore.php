<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\MappedTable\Buffer\DeferredObservations;
use Ultra\MappedTable\MappedKey;
use Ultra\MappedTable\MappedRow;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;

final readonly class StateStore
{
    private StateMetadataRegistry $metadataRegistry;

    public function __construct(
        StateMetadataRegistry $metadataRegistry,
        private StateRowSets $rowSets,
        private UltraNormalizer $normalizer,
    ) {
        $this->metadataRegistry = $metadataRegistry->forRowSets($rowSets);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     *
     * @return Future<T|null>
     */
    public function load(string $stateClass, int|string|object $id, array $scope = []): Future
    {
        return $this->read($stateClass, $id, $scope, observe: false);
    }

    /**
     * Read this unit of work's view and register its optimistic expectations for flush.
     * A missing state registers an absence expectation; no database lock is acquired during the read.
     *
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     * @return Future<T|null>
     */
    public function observe(string $stateClass, int|string|object $id, array $scope = []): Future
    {
        return $this->read($stateClass, $id, $scope, observe: true);
    }

    /**
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     * @param iterable<int|string|object> $ids
     * @return Future<list<T|null>>
     */
    public function loadMany(string $stateClass, iterable $ids, array $scope = []): Future
    {
        return $this->readMany($stateClass, $ids, $scope, observe: false);
    }

    /**
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     * @param iterable<int|string|object> $ids
     * @return Future<list<T|null>>
     */
    public function observeMany(string $stateClass, iterable $ids, array $scope = []): Future
    {
        return $this->readMany($stateClass, $ids, $scope, observe: true);
    }

    /**
     * @internal Await the group, then accept validated inputs in order before returning to the handler.
     * @template T of object
     * @param class-string<T> $stateClass
     * @param list<int|string|object> $ids
     * @param array<string, mixed> $scope
     * @return array{Future<list<T|null>>, DeferredObservations}
     */
    public function prepareObservations(string $stateClass, array $ids, array $scope = []): array
    {
        $observations = new DeferredObservations();
        $read = 1 === count($ids)
            ? $this->read($stateClass, $ids[0], $scope, $observations)->then(
                /** @param T|null $state */
                static fn(?object $state): array => [$state],
            )
            : $this->readMany($stateClass, $ids, $scope, $observations);

        return [$read, $observations];
    }

    /**
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     * @param iterable<int|string|object> $ids
     * @return Future<list<T|null>>
     */
    private function readMany(
        string $stateClass,
        iterable $ids,
        array $scope,
        bool|DeferredObservations $observe,
    ): Future {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        $normalizedIds = [];
        $keys = [];
        foreach ($ids as $id) {
            $this->assertIdentifierType($metadata, $id);
            $normalized = is_object($id) ? $this->normalizer->toScalar($id) : $id;
            $normalizedIds[] = $normalized;
            $keys[] = $metadata->keyFromNormalizedId($normalized);
        }
        if ([] === $keys) {
            return Futures::value([]);
        }

        $table = $this->rowSets->tableFor($metadata);
        $read = $table->readMany(
            $keys,
            $metadata->selectedColumns(),
            $observe,
            $metadata->optimisticColumnSet,
            $this->scopeColumns($metadata, $scope),
        );
        $hydrate = /** @param list<array<string,mixed>|null> $rows */ function (array $rows) use (
            $metadata,
            $normalizedIds,
            $observe,
            $stateClass,
        ): array {
            $payloads = [];
            foreach ($rows as $index => $row) {
                if (null === $row) {
                    continue;
                }
                $payloads[$index] = $metadata->payloadFromRow($normalizedIds[$index], $row);
            }
            $collections = [];
            foreach ($metadata->collections as $collection) {
                $owners = [];
                foreach ($payloads as $index => $payload) {
                    $owners[$index] = $collection->ownerKey(
                        $normalizedIds[$index],
                        $metadata->scopeFromNormalized($payload),
                    );
                }
                $collections[] = [$collection, $this->rowSets->rowsForCollections($collection, $owners, $observe)];
            }
            foreach ($collections as [$collection, $itemsByOwner]) {
                foreach ($itemsByOwner->await() as $index => $items) {
                    $payloads[$index][$collection->property] = array_map($collection->payloadFromRow(...), $items);
                }
            }
            $states = [];
            foreach ($normalizedIds as $index => $_) {
                $states[] = isset($payloads[$index])
                    ? $this->normalizer->fromScalar($payloads[$index], $stateClass)
                    : null;
            }
            return $states;
        };
        return [] === $metadata->collections ? $read->then($hydrate) : $table->track(Futures::after($read, $hydrate));
    }

    /**
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     * @return Future<T|null>
     */
    private function read(
        string $stateClass,
        int|string|object $id,
        array $scope,
        bool|DeferredObservations $observe,
    ): Future {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        $this->assertIdentifierType($metadata, $id);
        $normalizedId = is_object($id) ? $this->normalizer->toScalar($id) : $id;
        $key = $metadata->keyFromNormalizedId($normalizedId);
        $table = $this->rowSets->tableFor($metadata);
        $handle = $table->withKey($key, $this->scopeColumns($metadata, $scope));
        $columns = $metadata->selectedColumns();
        $row = $observe
            ? $handle->observeProjectedColumns(
                $columns,
                $metadata->optimisticColumnSet,
                $observe instanceof DeferredObservations ? $observe : null,
            )
            : $handle->get($columns);

        $hydrate = /** @param array<string,mixed>|null $values */ fn(?array $values): ?object => null === $values
            ? null
            : $this->hydrate($stateClass, $metadata, $normalizedId, $values, $observe);
        return [] === $metadata->collections ? $row->then($hydrate) : $table->track(Futures::after($row, $hydrate));
    }

    /**
     * @template T of object
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $row
     * @return T
     */
    private function hydrate(
        string $stateClass,
        StateMetadata $metadata,
        mixed $normalizedId,
        array $row,
        bool|DeferredObservations $observe,
    ): object {
        $payload = $metadata->payloadFromRow($normalizedId, $row);
        $collections = [];
        foreach ($metadata->collections as $collection) {
            $owner = $collection->ownerKey($normalizedId, $metadata->scopeFromNormalized($payload));
            $collections[] = [$collection, $this->rowSets->rowsForCollection($collection, $owner, $observe)];
        }
        foreach ($collections as [$collection, $rows]) {
            $payload[$collection->property] = array_map($collection->payloadFromRow(...), $rows->await());
        }

        return $this->normalizer->fromScalar($payload, $stateClass);
    }

    /**
     * Read only the root row's presence, without hydration, collections or optimistic expectations.
     * Includes this unit of work's buffered inserts and deletions.
     *
     * @param class-string $stateClass
     * @param array<string, mixed> $scope
     * @return Future<bool>
     */
    public function exists(string $stateClass, int|string|object $id, array $scope = []): Future
    {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        $this->assertIdentifierType($metadata, $id);
        $normalizedId = is_object($id) ? $this->normalizer->toScalar($id) : $id;
        $key = $metadata->keyFromNormalizedId($normalizedId);

        return $this->rowSets
            ->tableFor($metadata)
            ->withKey($key, $this->scopeColumns($metadata, $scope))
            ->get([])
            ->then(static fn(?array $row): bool => null !== $row);
    }

    /**
     * Observe only the root row's presence in this unit of work's view.
     * Selects identifier columns without hydrating the state or loading its collections.
     * Presence or absence is checked at flush; column values and collections are not expected.
     *
     * @param class-string $stateClass
     * @param array<string, mixed> $scope
     * @return Future<bool>
     */
    public function observeExists(string $stateClass, int|string|object $id, array $scope = []): Future
    {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        $this->assertIdentifierType($metadata, $id);
        $normalizedId = is_object($id) ? $this->normalizer->toScalar($id) : $id;
        $key = $metadata->keyFromNormalizedId($normalizedId);

        return $this->rowSets
            ->tableFor($metadata)
            ->withKey($key, $this->scopeColumns($metadata, $scope))
            ->observe([])
            ->then(static fn(?array $row): bool => null !== $row);
    }

    public function save(object $state): void
    {
        [$metadata, $normalizedState] = $this->normalizeState($state);
        $key = $metadata->keyFromNormalizedState($normalizedState);
        $scope = $metadata->scopeFromNormalized($normalizedState);
        $columns = $metadata->columnsFromNormalized($normalizedState);
        $normalizedId = $normalizedState[$metadata->idProperty];

        $this->rowSets->forSave($metadata, $key, $scope)->upsert()->setColumns($columns);

        foreach ($metadata->collections as $collection) {
            $owner = $collection->ownerKey($normalizedId, $scope);
            $this->rowSets->reconcileCollection(
                $collection,
                $owner,
                $this->collectionRows(
                    $collection,
                    $owner,
                    $this->normalizedCollectionItems($metadata, $normalizedState, $collection),
                ),
            );
        }
    }

    /** Delete by mapped identity, preserving any expectations registered at read time. */
    public function deleteState(object $state): void
    {
        [$metadata, $normalizedState] = $this->normalizeState($state);
        $this->rowSets->delete(
            $metadata,
            $normalizedState[$metadata->idProperty],
            $metadata->scopeFromNormalized($normalizedState),
        );
    }

    /**
     * Buffer deletion of the root row and the collections declared by this state class.
     * Existing optimistic expectations are retained; no state or collection is read here.
     *
     * @param class-string $stateClass
     * @param array<string, mixed> $scope
     */
    public function delete(string $stateClass, int|string|object $id, array $scope = []): void
    {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        $this->assertIdentifierType($metadata, $id);
        $normalizedId = is_object($id) ? $this->normalizer->toScalar($id) : $id;
        $this->rowSets->delete($metadata, $normalizedId, $this->scopeColumns($metadata, $scope));
    }

    /**
     * Register a cooperative guard on this state's mapped row for the flush transaction.
     * Every action affecting the guarded invariant must request the same guard.
     */
    public function lock(object $state): void
    {
        [$metadata, $normalizedState] = $this->normalizeState($state);
        $key = $metadata->keyFromNormalizedState($normalizedState);
        $scope = $metadata->scopeFromNormalized($normalizedState);
        $this->rowSets->lock($metadata->tableId, [] === $scope ? $key : $key->mergedWith(new MappedKey($scope)));
    }

    public function expect(object $state): void
    {
        [$metadata, $normalizedState] = $this->normalizeState($state);
        $key = $metadata->keyFromNormalizedState($normalizedState);
        $normalizedId = $normalizedState[$metadata->idProperty];
        $expectedColumns = $metadata->optimisticColumnsFromNormalized($normalizedState);

        $scope = $metadata->scopeFromNormalized($normalizedState);
        $this->rowSets
            ->tableFor($metadata)
            ->withKey($key, $scope)
            ->expectPresent()
            ->expectColumnValues($expectedColumns);

        foreach ($metadata->collections as $collection) {
            $items = $this->normalizedCollectionItems($metadata, $normalizedState, $collection);
            $owner = $collection->ownerKey($normalizedId, $scope);
            $this->rowSets->expectCollection($collection, $owner, $this->collectionRows($collection, $owner, $items));
        }
    }

    /**
     * Read committed data now, then require the same result before writing at flush.
     *
     * @template T
     * @param callable(): T $query Read-only query using the flush transaction's connection.
     * @return T
     */
    public function observeQuery(callable $query, ?string $name = null): mixed
    {
        $result = $query();
        $this->expectQuery($query, $result, $name);

        return $result;
    }

    /**
     * The callback must return a stable scalar, null or array of these values, without reading buffered writes.
     * Comparison is strict; normalize SQL types and sort unordered results in the callback.
     *
     * @param callable(): mixed $query
     */
    public function expectQuery(callable $query, mixed $expected, ?string $name = null): void
    {
        $this->rowSets->expectQuery($query, $expected, $name);
    }

    /**
     * Buffer an optimistic expectation that the target row does not exist yet.
     *
     * The expectation is checked at flush, and a later save of the same mapped row becomes an insert.
     *
     * @template T of object
     *
     * @param class-string<T> $stateClass
     * @param array<string, mixed> $scope
     */
    public function expectMissing(string $stateClass, int|string|object $id, array $scope = []): void
    {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);

        $this->assertIdentifierType($metadata, $id);
        $normalizedId = is_object($id) ? $this->normalizer->toScalar($id) : $id;
        $this->rowSets
            ->tableFor($metadata)
            ->withKey($metadata->keyFromNormalizedId($normalizedId), $this->scopeColumns($metadata, $scope))
            ->expectAbsent();
    }

    /**
     * @internal Group decision reads by their mapped scope.
     * @param class-string $stateClass
     * @param array<string,mixed> $scope
     */
    public function scopeFingerprint(string $stateClass, array $scope): string
    {
        $metadata = $this->metadataRegistry->metadataFor($stateClass);
        return $this->rowSets
            ->tableFor($metadata)
            ->mappingForCoordination()
            ->scope($this->scopeColumns($metadata, $scope))
            ->fingerprint();
    }

    /**
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    private function scopeColumns(StateMetadata $metadata, array $scope): array
    {
        if ([] === $scope) {
            return [];
        }

        $columns = [];
        foreach ($scope as $property => $value) {
            $column = $metadata->scopePropertyColumns[$property] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown scope property "%s".',
                $property,
            ));
            $columns[$column] = is_object($value) ? $this->normalizer->toScalar($value) : $value;
        }
        return $columns;
    }

    /**
     * @return array{StateMetadata, array<array-key, mixed>}
     */
    private function normalizeState(object $state): array
    {
        $metadata = $this->metadataRegistry->metadataFor($state::class);
        $normalizedState = $this->normalizer->toScalar($state);
        if (!is_array($normalizedState)) {
            throw new \LogicException(sprintf('State "%s" must normalize to an array.', $metadata->stateClass));
        }

        return [$metadata, $normalizedState];
    }

    /**
     * @param list<array<array-key, mixed>> $items
     * @return iterable<MappedRow>
     */
    private function collectionRows(StateCollectionMetadata $collection, MappedKey $ownerKey, array $items): iterable
    {
        foreach ($items as $item) {
            yield new MappedRow($collection->itemKey($item, $ownerKey), $collection->columnsFromNormalized($item));
        }
    }

    /**
     * @param array<array-key, mixed> $normalizedState
     *
     * @return list<array<array-key, mixed>>
     */
    private function normalizedCollectionItems(
        StateMetadata $metadata,
        array $normalizedState,
        StateCollectionMetadata $collection,
    ): array {
        if (
            !array_key_exists($collection->property, $normalizedState)
            || !is_array($normalizedState[$collection->property])
        ) {
            throw new \LogicException(sprintf(
                'State "%s" collection "%s" must normalize to an array.',
                $metadata->stateClass,
                $collection->property,
            ));
        }

        $items = [];
        foreach ($normalizedState[$collection->property] as $item) {
            if (is_object($item)) {
                $item = $this->normalizer->toScalar($item);
            }

            if (!is_array($item)) {
                throw new \LogicException(sprintf(
                    'State "%s" collection "%s" items must normalize to arrays.',
                    $metadata->stateClass,
                    $collection->property,
                ));
            }

            $items[] = $item;
        }

        return $items;
    }

    private function assertIdentifierType(StateMetadata $metadata, int|string|object $id): void
    {
        $matches = match ($metadata->idType) {
            'int' => is_int($id),
            'string' => is_string($id),
            default => is_object($id) && is_a($id, $metadata->idType),
        };
        if (!$matches) {
            throw new \InvalidArgumentException(sprintf(
                'State "%s" expects identifier type %s, got %s.',
                $metadata->stateClass,
                $metadata->idType,
                get_debug_type($id),
            ));
        }
    }
}
