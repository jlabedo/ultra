<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateCollection;
use Ultra\StateStore\Attribute\StateColumn;
use Ultra\StateStore\Attribute\StateEmbedded;
use Ultra\StateStore\Attribute\StateId;
use Ultra\StateStore\Exception\InvalidStateConfigurationException;

/** @internal Attribute mapping shared by state injection and storage compilation. */
final readonly class StateDeclaration
{
    /**
     * @param class-string $stateClass
     * @param array<string, string> $propertyColumns
     * @param array<string, string> $optimisticPropertyColumns
     * @param array<string, array{\ReflectionProperty, StateEmbedded}> $embedded
     * @param array<string, StateCollection> $collections
     */
    private function __construct(
        public string $stateClass,
        public string $tableId,
        public \ReflectionProperty $idProperty,
        public array $propertyColumns,
        public array $optimisticPropertyColumns,
        public array $embedded,
        public array $collections,
    ) {}

    /** @param class-string $stateClass */
    public static function read(string $stateClass): self
    {
        if (!class_exists($stateClass)) {
            throw new InvalidStateConfigurationException(sprintf(
                'Cannot map state "%s" because the class does not exist.',
                $stateClass,
            ));
        }

        $reflection = new \ReflectionClass($stateClass);
        $attributes = $reflection->getAttributes(State::class);
        if (1 !== count($attributes)) {
            throw new InvalidStateConfigurationException(sprintf(
                'State "%s" must declare exactly one #[%s].',
                $stateClass,
                State::class,
            ));
        }
        $state = $attributes[0]->newInstance();
        $properties = self::instanceProperties($reflection);

        $idProperties = array_values(array_filter(
            $properties,
            static fn(\ReflectionProperty $property): bool => [] !== $property->getAttributes(StateId::class),
        ));
        if (1 !== count($idProperties)) {
            throw new InvalidStateConfigurationException(sprintf(
                'State "%s" must declare exactly one #[%s] property.',
                $stateClass,
                StateId::class,
            ));
        }

        $idProperty = $idProperties[0];
        $propertyColumns = [];
        $optimisticPropertyColumns = [];
        $embedded = [];
        $collections = [];

        foreach ($properties as $property) {
            if ($property === $idProperty) {
                continue;
            }

            $columnAttributes = $property->getAttributes(StateColumn::class);
            $collectionAttributes = $property->getAttributes(StateCollection::class);
            $embeddedAttributes = $property->getAttributes(StateEmbedded::class);
            if (1 < count(array_filter([$columnAttributes, $collectionAttributes, $embeddedAttributes]))) {
                throw new InvalidStateConfigurationException(sprintf(
                    'State "%s" property "%s" cannot declare more than one state mapping attribute.',
                    $stateClass,
                    $property->getName(),
                ));
            }

            if ([] !== $collectionAttributes) {
                $collections[$property->getName()] = $collectionAttributes[0]->newInstance();
                continue;
            }

            if ([] !== $embeddedAttributes) {
                $embedded[$property->getName()] = [$property, $embeddedAttributes[0]->newInstance()];
                continue;
            }

            $column = [] === $columnAttributes ? new StateColumn() : $columnAttributes[0]->newInstance();
            $columnName = $column->name ?? self::columnName($property->getName());
            $propertyColumns[$property->getName()] = $columnName;
            if ($column->optimistic) {
                $optimisticPropertyColumns[$property->getName()] = $columnName;
            }
        }

        return new self(
            $stateClass,
            $state->tableId,
            $idProperty,
            $propertyColumns,
            $optimisticPropertyColumns,
            $embedded,
            $collections,
        );
    }

    /**
     * @param class-string $class
     * @param array<string, string> $properties
     * @param list<string> $columns
     * @return array<string, string>
     */
    public static function resolveScope(string $class, array $properties, array $columns): array
    {
        if ([] === $columns) {
            return [];
        }

        $scope = array_intersect($properties, $columns);
        if (count($scope) !== count($columns)) {
            throw new InvalidStateConfigurationException(sprintf(
                'State "%s" must map every scope column [%s] as a property.',
                $class,
                implode(', ', $columns),
            ));
        }

        return $scope;
    }

    /** @return list<\ReflectionProperty> */
    public static function instanceProperties(\ReflectionClass $reflection): array
    {
        $properties = array_values(array_filter(
            $reflection->getProperties(),
            static fn(\ReflectionProperty $property): bool => !$property->isStatic(),
        ));
        usort(
            $properties,
            static fn(
                \ReflectionProperty $left,
                \ReflectionProperty $right,
            ): int => $left->getName() <=> $right->getName(),
        );

        return $properties;
    }

    public static function columnName(string $property): string
    {
        $words = preg_replace('/([A-Z]+)([A-Z][a-z])/', '$1_$2', $property);
        assert(null !== $words, 'The column naming expression is valid.');
        $words = preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $words);
        assert(null !== $words, 'The column naming expression is valid.');

        return strtolower($words);
    }
}
