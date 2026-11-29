<?php

declare(strict_types=1);

namespace Ultra\Projection\InMemory;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Projection\ProjectionState;
use Ultra\Projection\ProjectionStateRepository;

/** Single-process adapter, without durable transactions or cross-process barriers. */
final class InMemoryProjectionStateRepository implements ProjectionStateRepository
{
    /** @var InMemoryArray<array<string, ProjectionState>> */
    private readonly InMemoryArray $states;

    public function __construct(?InMemoryStorage $storage = null)
    {
        /** @var array<string, ProjectionState> $states */
        $states = [];
        $this->states = $storage?->array(self::class, $states) ?? new InMemoryArray($states);
    }

    public function lockForAppend(array $projectionIds): void {}

    public function lockRegistrationShared(): void {}

    public function lockRegistrationExclusive(): void {}

    public function lockShared(string $projectionId): void {}

    public function lockExclusive(string $projectionId): void {}

    public function find(string $projectionId): ?ProjectionState
    {
        return $this->states->values[$projectionId] ?? null;
    }

    public function findMany(array $projectionIds): array
    {
        $found = [];
        foreach ($projectionIds as $id) {
            if (!isset($this->states->values[$id])) {
                continue;
            }
            $found[$id] = $this->states->values[$id];
        }

        return $found;
    }

    public function all(): array
    {
        return array_values($this->states->values);
    }

    public function save(ProjectionState $state): void
    {
        $this->states->values[$state->projectionId] = $state;
    }
}
