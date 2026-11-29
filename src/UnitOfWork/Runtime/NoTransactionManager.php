<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

final readonly class NoTransactionManager implements TransactionManager
{
    public function isTransactionActive(): bool
    {
        return false;
    }

    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        return $callback();
    }
}
