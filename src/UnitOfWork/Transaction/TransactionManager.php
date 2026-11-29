<?php

declare(strict_types=1);

namespace Ultra\Transaction;

interface TransactionManager
{
    public function isTransactionActive(): bool;

    /**
     * Commit an owned transaction after successful work and roll it back on failure.
     * A failure in joined work marks the enclosing transaction rollback-only before propagating.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed;
}
