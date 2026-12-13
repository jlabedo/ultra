<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork\Tests\Support;

use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

final class RecordingTransactionManager implements TransactionManager
{
    use ManagesTransactions;

    private bool $active = false;

    public function __construct(
        private CallLog $log,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->active;
    }

    public function beginTransaction(): void
    {
        $this->active = true;
        $this->log->entries[] = 'transaction:begin';
    }

    public function commit(): void
    {
        $this->active = false;
        $this->log->entries[] = 'transaction:commit';
    }

    public function rollBack(): void
    {
        $this->active = false;
        $this->log->entries[] = 'transaction:rollback';
    }

    public function setRollbackOnly(): void {}
}
