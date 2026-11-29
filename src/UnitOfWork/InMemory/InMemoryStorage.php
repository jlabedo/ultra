<?php

declare(strict_types=1);

namespace Ultra\InMemory;

/** Backing data shared by adapters in one PHP process. */
final class InMemoryStorage
{
    /** @var array<array-key, object> */
    private array $values = [];

    private readonly InMemoryTransactions $transactions;

    public function __construct()
    {
        $this->transactions = new InMemoryTransactions();
    }

    /**
     * @template T of array
     * @param T $initial
     * @return InMemoryArray<T>
     */
    public function array(string $id, array $initial): InMemoryArray
    {
        return $this->getOrCreate($id, function () use ($initial): InMemoryArray {
            $array = new InMemoryArray($initial);
            $this->transactions->enlist($array->snapshot(...));

            return $array;
        });
    }

    /** Sequence values remain allocated after rollback. */
    public function sequence(string $id): InMemorySequence
    {
        return $this->getOrCreate($id, static fn() => new InMemorySequence());
    }

    /**
     * Store backing data under an ID that always uses the same type.
     *
     * @template T of object
     * @param callable(): T $factory
     * @return T
     */
    public function getOrCreate(string $id, callable $factory): object
    {
        if (!isset($this->values[$id])) {
            $this->values[$id] = $factory();
        }

        /** @var T */
        return $this->values[$id];
    }

    public function transactions(): InMemoryTransactions
    {
        return $this->transactions;
    }
}
