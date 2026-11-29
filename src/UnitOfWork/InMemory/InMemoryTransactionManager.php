<?php

declare(strict_types=1);

namespace Ultra\InMemory;

use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Manages a shared memory transaction and can join it to another transaction manager. */
final readonly class InMemoryTransactionManager implements TransactionManager
{
    public function __construct(
        private InMemoryStorage $storage,
        private ?TransactionManager $inner = null,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->storage->transactions()->isActive() || ($this->inner?->isTransactionActive() ?? false);
    }

    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        $transactions = $this->storage->transactions();
        if ($transactions->isActive()) {
            if (TransactionMode::Own === $mode) {
                throw new \LogicException('The in-memory transaction manager must own its transaction.');
            }

            return $transactions->join(fn(): mixed => $this->delegate($callback, $mode));
        }

        if ($this->inner?->isTransactionActive()) {
            throw new \LogicException('Open transactions through the shared in-memory transaction manager.');
        }

        if (TransactionMode::JoinIfActive === $mode) {
            return $this->delegate($callback, $mode);
        }

        return $transactions->withSnapshots(fn(): mixed => $this->delegate(static function () use (
            $transactions,
            $callback,
        ): mixed {
            $result = $callback();
            $transactions->assertCommittable();

            return $result;
        }, $mode));
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function delegate(callable $callback, TransactionMode $mode): mixed
    {
        return null === $this->inner ? $callback() : $this->inner->transactional($callback, $mode);
    }
}
