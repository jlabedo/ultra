<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\StateStore\Exception\UnknownStateException;

/** @phpstan-import-type StateMetadataDefinition from StateMetadata */
final readonly class StateMetadataRegistry
{
    /** @internal Compile-time property names used by state injection. */
    public const string SCOPE_PROPERTIES = 'ultra.state_store.scope_properties';

    /** @var array<class-string, StateMetadata> */
    private array $metadata;

    /**
     * @param array<class-string, StateMetadataDefinition|StateMetadata> $metadata
     */
    public function __construct(
        array $metadata,
        private bool $scopesCompiled = false,
    ) {
        $resolved = [];

        foreach ($metadata as $stateClass => $definition) {
            $resolved[$stateClass] = $definition instanceof StateMetadata
                ? $definition
                : StateMetadata::fromArray($definition);
        }

        $this->metadata = $resolved;
    }

    /** @internal Bind object views to their physical tables once, including for manual assembly. */
    public function forRowSets(StateRowSets $rows): self
    {
        if ($this->scopesCompiled) {
            return $this;
        }

        $metadata = $this->metadata;
        foreach ($metadata as $class => $state) {
            $columns = $rows->scopeColumns($state);
            if ([] !== $columns && [] === $state->scopePropertyColumns) {
                $metadata[$class] = $state->withScope($columns);
            }
        }

        return $metadata === $this->metadata ? $this : clone($this, ['metadata' => $metadata]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $stateClass
     */
    public function metadataFor(string $stateClass): StateMetadata
    {
        $metadata = $this->metadata[$stateClass] ?? null;
        if (!$metadata instanceof StateMetadata) {
            throw new UnknownStateException($stateClass);
        }

        return $metadata;
    }

    /**
     * @param class-string $stateClass
     */
    public function has(string $stateClass): bool
    {
        return isset($this->metadata[$stateClass]);
    }
}
