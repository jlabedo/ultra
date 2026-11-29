<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** @internal Extends the configured manager's transaction to the session's in-memory stores. */
final readonly class InMemoryTransactionManager implements TransactionManager
{
    public function __construct(
        private TransactionManager $inner,
        private InMemoryTestSession $session,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->session->transactions()->isActive() || $this->inner->isTransactionActive();
    }

    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        $transactions = $this->session->transactions();
        if ($transactions->isActive()) {
            if (TransactionMode::Own === $mode) {
                throw new \LogicException('The in-memory transaction manager must own its transaction.');
            }

            return $transactions->join(fn(): mixed => $this->inner->transactional($callback, $mode));
        }

        if ($this->inner->isTransactionActive()) {
            throw new \LogicException(
                'Open transactions through the decorated transaction manager in in-memory tests.',
            );
        }

        if (TransactionMode::JoinIfActive === $mode) {
            return $this->inner->transactional($callback, $mode);
        }

        return $transactions->withSnapshots(fn(): mixed => $this->inner->transactional(static function () use (
            $transactions,
            $callback,
        ): mixed {
            $result = $callback();
            $transactions->assertCommittable();

            return $result;
        }, $mode));
    }
}
