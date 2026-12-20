<?php

declare(strict_types=1);

namespace Ultra\StateStore;

use Ultra\StateStore\Exception\UnknownStateException;

/** @phpstan-import-type StateMetadataDefinition from StateMetadata */
final class StateMetadataRegistry
{
    /** @var array<class-string, StateMetadata> */
    private array $resolved = [];

    /**
     * @param array<class-string, StateMetadataDefinition|StateMetadata> $metadata
     */
    public function __construct(
        private readonly array $metadata,
        private readonly bool $scopesCompiled = false,
    ) {}

    /** @internal Bind object views to their physical tables once, including for manual assembly. */
    public function forRowSets(StateRowSets $rows): self
    {
        if ($this->scopesCompiled) {
            return $this;
        }

        $scoped = [];
        foreach ($this->metadata as $class => $_) {
            $state = $this->metadataFor($class);
            $columns = $rows->scopeColumns($state);
            if ([] !== $columns && [] === $state->scopePropertyColumns) {
                $scoped[$class] = $state->withScope($columns);
            }
        }

        return [] === $scoped ? $this : clone($this, ['resolved' => $scoped + $this->resolved]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $stateClass
     */
    public function metadataFor(string $stateClass): StateMetadata
    {
        if (isset($this->resolved[$stateClass])) {
            return $this->resolved[$stateClass];
        }

        $definition = $this->metadata[$stateClass] ?? throw new UnknownStateException($stateClass);

        return $this->resolved[$stateClass] = $definition instanceof StateMetadata
            ? $definition
            : StateMetadata::fromArray($definition);
    }

    /**
     * @param class-string $stateClass
     */
    public function has(string $stateClass): bool
    {
        return isset($this->metadata[$stateClass]);
    }
}
