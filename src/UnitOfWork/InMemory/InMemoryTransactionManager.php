<?php

declare(strict_types=1);

namespace Ultra\InMemory;

use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/** Manages a shared memory transaction and can join it to another transaction manager. */
final readonly class InMemoryTransactionManager implements TransactionManager
{
    use ManagesTransactions;

    public function __construct(
        private InMemoryStorage $storage,
        private ?TransactionManager $inner = null,
    ) {}

    public function isTransactionActive(): bool
    {
        if (!$this->storage->transactions()->isActive() && $this->inner?->isTransactionActive()) {
            throw new \LogicException('Open transactions through the shared in-memory transaction manager.');
        }

        return $this->storage->transactions()->isActive();
    }

    public function beginTransaction(): void
    {
        if ($this->isTransactionActive()) {
            throw new \LogicException('The in-memory transaction manager must own its transaction.');
        }
        $this->storage->transactions()->beginTransaction();
        try {
            $this->inner?->beginTransaction();
        } catch (\Throwable $failure) {
            $this->storage->transactions()->rollBack();
            throw $failure;
        }
    }

    public function commit(): void
    {
        $this->storage->transactions()->assertCommittable();
        $this->inner?->commit();
        $this->storage->transactions()->clear();
    }

    public function rollBack(): void
    {
        try {
            if ($this->inner?->isTransactionActive()) {
                $this->inner->rollBack();
            }
        } finally {
            $this->storage->transactions()->rollBack();
        }
    }

    public function setRollbackOnly(): void
    {
        $this->storage->transactions()->setRollbackOnly();
    }
}
