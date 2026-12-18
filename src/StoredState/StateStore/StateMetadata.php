<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\MappedTable\MappedKey;

/**
 * @phpstan-import-type StateEmbeddedMetadataDefinition from StateEmbeddedMetadata
 * @phpstan-import-type StateCollectionMetadataDefinition from StateCollectionMetadata
 *
 * @phpstan-type StateMetadataDefinition array{
 *     stateClass: class-string,
 *     tableName: string,
 *     idProperty: string,
 *     idType: 'int'|'string'|class-string,
 *     idScalar: bool,
 *     idPropertyColumns: array<string, string>,
 *     propertyColumns: array<string, string>,
 *     optimisticPropertyColumns: array<string, string>,
 *     scopePropertyColumns?: array<string, string>,
 *     completeKey?: list<string>,
 *     readColumns?: list<string>,
 *     optimisticColumnSet?: array<string, true>,
 *     embedded?: array<string, StateEmbeddedMetadataDefinition>,
 *     collections?: array<string, StateCollectionMetadataDefinition>
 * }
 */
final readonly class StateMetadata
{
    /** @var array<string, string> */
    private array $writablePropertyColumns;

    /** @var list<string> */
    private array $completeKey;

    /** @var list<string> */
    private array $readColumns;

    /** @var array<string, true> */
    public array $optimisticColumnSet;

    /**
     * @param class-string                            $stateClass
     * @param array<string, string>                   $idPropertyColumns
     * @param array<string, string>                   $propertyColumns
     * @param array<string, string>                   $optimisticPropertyColumns
     * @param array<string, StateEmbeddedMetadata>    $embedded
     * @param array<string, StateCollectionMetadata>  $collections
     * @param 'int'|'string'|class-string $idType
     * @param array<string, string>                   $scopePropertyColumns
     * @param list<string>|null                      $completeKey
     * @param list<string>|null                      $readColumns
     * @param array<string, true>|null                $optimisticColumnSet
     */
    public function __construct(
        public string $stateClass,
        public string $tableName,
        public string $idProperty,
        public string $idType,
        public bool $idScalar,
        public array $idPropertyColumns,
        public array $propertyColumns,
        public array $optimisticPropertyColumns,
        public array $embedded = [],
        public array $collections = [],
        ?array $completeKey = null,
        ?array $readColumns = null,
        ?array $optimisticColumnSet = null,
        public array $scopePropertyColumns = [],
    ) {
        if (null === $completeKey) {
            $completeKey = array_values($idPropertyColumns);
            sort($completeKey, SORT_STRING);
        }
        if (null === $readColumns) {
            $readColumns = array_values($propertyColumns);
            foreach ($embedded as $part) {
                $readColumns = [...$readColumns, ...$part->selectedColumns()];
            }
        }
        if (null === $optimisticColumnSet) {
            $optimisticColumnSet = array_fill_keys(array_values($optimisticPropertyColumns), true);
            foreach ($embedded as $part) {
                $optimisticColumnSet += array_fill_keys(array_values($part->optimisticPropertyColumns), true);
            }
        }
        $this->writablePropertyColumns = [] === $scopePropertyColumns
            ? $propertyColumns
            : array_diff_key($propertyColumns, $scopePropertyColumns);
        $this->completeKey = $completeKey;
        $this->readColumns = $readColumns;
        $this->optimisticColumnSet = $optimisticColumnSet;
    }

    /** @param StateMetadataDefinition $definition */
    public static function fromArray(array $definition): self
    {
        return new self(
            stateClass: $definition['stateClass'],
            tableName: $definition['tableName'],
            idProperty: $definition['idProperty'],
            idType: $definition['idType'],
            idScalar: $definition['idScalar'],
            idPropertyColumns: $definition['idPropertyColumns'],
            propertyColumns: $definition['propertyColumns'],
            optimisticPropertyColumns: $definition['optimisticPropertyColumns'],
            embedded: array_map(StateEmbeddedMetadata::fromArray(...), $definition['embedded'] ?? []),
            collections: array_map(StateCollectionMetadata::fromArray(...), $definition['collections'] ?? []),
            completeKey: $definition['completeKey'] ?? null,
            readColumns: $definition['readColumns'] ?? null,
            optimisticColumnSet: $definition['optimisticColumnSet'] ?? null,
            scopePropertyColumns: $definition['scopePropertyColumns'] ?? [],
        );
    }

    /** @return StateMetadataDefinition */
    public function toArray(): array
    {
        return [
            'stateClass' => $this->stateClass,
            'tableName' => $this->tableName,
            'idProperty' => $this->idProperty,
            'idType' => $this->idType,
            'idScalar' => $this->idScalar,
            'idPropertyColumns' => $this->idPropertyColumns,
            'propertyColumns' => $this->propertyColumns,
            'optimisticPropertyColumns' => $this->optimisticPropertyColumns,
            'completeKey' => $this->completeKey,
            'readColumns' => $this->readColumns,
            'optimisticColumnSet' => $this->optimisticColumnSet,
            'scopePropertyColumns' => $this->scopePropertyColumns,
            'embedded' => array_map(
                static fn(StateEmbeddedMetadata $embedded): array => $embedded->toArray(),
                $this->embedded,
            ),
            'collections' => array_map(
                static fn(StateCollectionMetadata $collection): array => $collection->toArray(),
                $this->collections,
            ),
        ];
    }

    /** @return list<string> */
    public function keyColumns(): array
    {
        return $this->completeKey;
    }

    /** @param list<string> $columns */
    public function withScope(array $columns): self
    {
        return $this->withScopeProperties(StateDeclaration::resolveScope(
            $this->stateClass,
            $this->propertyColumns,
            $columns,
        ));
    }

    /**
     * @internal Bind properties already resolved from the state declaration.
     * @param array<string, string> $scope
     */
    public function withScopeProperties(array $scope): self
    {
        return clone($this, [
            'scopePropertyColumns' => $scope,
            'writablePropertyColumns' => array_diff_key($this->propertyColumns, $scope),
            'optimisticPropertyColumns' => array_diff_key($this->optimisticPropertyColumns, $scope),
            'optimisticColumnSet' => array_diff_key($this->optimisticColumnSet, array_flip($scope)),
        ]);
    }

    /**
     * @param array<array-key, mixed> $state
     * @return array<string, mixed>
     */
    public function scopeFromNormalized(array $state): array
    {
        if ([] === $this->scopePropertyColumns) {
            return [];
        }

        $scope = [];
        foreach ($this->scopePropertyColumns as $property => $column) {
            $scope[$column] = $this->requireNormalizedValue($state, $property);
        }
        return $scope;
    }

    /** @return list<string> */
    public function selectedColumns(): array
    {
        return $this->readColumns;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function payloadFromRow(mixed $normalizedId, array $row): array
    {
        $payload = [$this->idProperty => $normalizedId];
        foreach ($this->propertyColumns as $property => $column) {
            $payload[$property] = array_key_exists($column, $row) ? $row[$column] : null;
        }
        foreach ($this->embedded as $embedded) {
            $payload[$embedded->property] = $embedded->payloadFromRow($row);
        }

        return $payload;
    }

    /** @param array<array-key, mixed> $normalizedState */
    public function keyFromNormalizedState(array $normalizedState): MappedKey
    {
        return $this->keyFromNormalizedId($this->requireNormalizedValue($normalizedState, $this->idProperty));
    }

    public function keyFromNormalizedId(mixed $normalizedId): MappedKey
    {
        if ($this->idScalar) {
            if (!is_int($normalizedId) && !is_string($normalizedId)) {
                throw new \LogicException(sprintf(
                    'State "%s" id must normalize to int|string, got %s.',
                    $this->stateClass,
                    get_debug_type($normalizedId),
                ));
            }

            return new MappedKey([array_values($this->idPropertyColumns)[0] => $normalizedId]);
        }

        if (!is_array($normalizedId)) {
            throw new \LogicException(sprintf(
                'State "%s" composite id must normalize to an array, got %s.',
                $this->stateClass,
                get_debug_type($normalizedId),
            ));
        }
        $expectedFields = array_keys($this->idPropertyColumns);
        $actualFields = array_keys($normalizedId);
        sort($expectedFields, SORT_STRING);
        sort($actualFields, SORT_STRING);
        if ($expectedFields !== $actualFields) {
            throw new \LogicException(sprintf(
                'State "%s" composite id normalized fields do not match compiled fields.',
                $this->stateClass,
            ));
        }

        $values = [];
        foreach ($this->idPropertyColumns as $property => $column) {
            $value = $normalizedId[$property];
            if (!is_int($value) && !is_string($value)) {
                throw new \LogicException(sprintf(
                    'State "%s" id component "%s" must normalize to int|string, got %s.',
                    $this->stateClass,
                    $property,
                    get_debug_type($value),
                ));
            }
            $values[$column] = $value;
        }

        return new MappedKey($values);
    }

    public function normalizedIdFromKey(MappedKey $key): int|string|array
    {
        $key->assertColumns($this->keyColumns());
        if ($this->idScalar) {
            return $key->value(array_values($this->idPropertyColumns)[0]);
        }

        $normalized = [];
        foreach ($this->idPropertyColumns as $property => $column) {
            $normalized[$property] = $key->value($column);
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $normalizedState
     * @return array<string, mixed>
     */
    public function columnsFromNormalized(array $normalizedState): array
    {
        $columns = [];
        foreach ($this->writablePropertyColumns as $property => $column) {
            $columns[$column] = $this->requireNormalizedValue($normalizedState, $property);
        }
        foreach ($this->embedded as $embedded) {
            $columns = [...$columns, ...$embedded->columnsFromNormalized($normalizedState)];
        }

        return $columns;
    }

    /**
     * @param array<array-key, mixed> $normalizedState
     * @return array<string, mixed>
     */
    public function optimisticColumnsFromNormalized(array $normalizedState): array
    {
        $columns = [];
        foreach ($this->optimisticPropertyColumns as $property => $column) {
            $columns[$column] = $this->requireNormalizedValue($normalizedState, $property);
        }
        foreach ($this->embedded as $embedded) {
            $columns = [...$columns, ...$embedded->optimisticColumnsFromNormalized($normalizedState)];
        }

        return $columns;
    }

    /** @param array<array-key, mixed> $normalizedState */
    private function requireNormalizedValue(array $normalizedState, string $property): mixed
    {
        if (!array_key_exists($property, $normalizedState)) {
            throw new \LogicException(sprintf(
                'State "%s" is missing normalized property "%s".',
                $this->stateClass,
                $property,
            ));
        }

        return $normalizedState[$property];
    }
}
