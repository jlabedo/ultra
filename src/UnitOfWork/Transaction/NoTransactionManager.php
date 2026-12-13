<?php

declare(strict_types=1);

namespace Ultra\Transaction;

final readonly class NoTransactionManager implements TransactionManager
{
    public function isTransactionActive(): bool
    {
        return false;
    }

    public function beginTransaction(): void {}

    public function commit(): void {}

    public function rollBack(): void {}

    public function setRollbackOnly(): void {}

    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        return $callback();
    }
}
