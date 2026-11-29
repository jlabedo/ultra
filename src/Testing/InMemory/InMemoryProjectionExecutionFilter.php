<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Projection\ProjectionExecutionFilter;

/** @internal */
final readonly class InMemoryProjectionExecutionFilter implements ProjectionExecutionFilter
{
    /** @param InMemoryArray<array<array-key, bool>> $disabled */
    private function __construct(
        private InMemoryArray $disabled,
    ) {}

    public static function forStorage(InMemoryStorage $storage): self
    {
        $disabled = $storage->getOrCreate(self::class, static function (): InMemoryArray {
            /** @var array<array-key, bool> $values */
            $values = [];

            return new InMemoryArray($values);
        });

        return new self($disabled);
    }

    public function disable(string ...$projectionIds): void
    {
        foreach ($projectionIds as $projectionId) {
            $this->disabled->values[$projectionId] = true;
        }
    }

    public function isEnabled(string $projectionId): bool
    {
        return !isset($this->disabled->values[$projectionId]);
    }
}
