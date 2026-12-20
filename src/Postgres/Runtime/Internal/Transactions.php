<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Closure;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/** @internal Resolve pending SQL before transaction control, including savepoints. */
final class Transactions implements TransactionManager
{
    use ManagesTransactions;

    public function __construct(
        private readonly TransactionManager $inner,
        private readonly Pipeline $pipeline,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->inner->isTransactionActive();
    }

    public function beginTransaction(): void
    {
        $this->control($this->inner->beginTransaction(...));
        $this->pipeline->managed = true;
    }

    public function commit(): void
    {
        try {
            $this->control($this->inner->commit(...));
        } finally {
            if (!$this->isTransactionActive()) {
                $this->pipeline->managed = false;
            }
        }
    }

    public function rollBack(): void
    {
        $this->control($this->inner->rollBack(...), rollback: $this->isTransactionActive());
        $this->pipeline->managed = false;
    }

    public function setRollbackOnly(): void
    {
        $this->inner->setRollbackOnly();
    }

    /** @param Closure(): void $operation */
    public function control(Closure $operation, bool $rollback = false): void
    {
        try {
            $this->pipeline->synchronize();
        } catch (\Throwable $failure) {
            if (!$rollback || $this->pipeline->error !== $failure) {
                throw $failure;
            }
        }
        $operation();
        if ($rollback) {
            $this->pipeline->recovered();
        }
    }
}
