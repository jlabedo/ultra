<?php

declare(strict_types=1);

namespace Ultra\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;

/** Shares a DBAL transaction and optionally overrides isolation for transactions it owns. */
final class DbalTransactionManager implements TransactionManager
{
    use ManagesTransactions;

    private ?TransactionIsolationLevel $previousIsolation = null;

    public function __construct(
        public readonly Connection $connection,
        private readonly ?TransactionIsolationLevel $isolationLevel = null,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->connection->isTransactionActive();
    }

    public function beginTransaction(): void
    {
        if ($this->isTransactionActive()) {
            throw new \LogicException('The transaction manager must own its database transaction.');
        }
        if (null !== $this->isolationLevel && $this->connection->getTransactionIsolation() !== $this->isolationLevel) {
            $this->previousIsolation = $this->connection->getTransactionIsolation();
            $this->connection->setTransactionIsolation($this->isolationLevel);
        }
        try {
            $this->connection->beginTransaction();
        } catch (\Throwable $failure) {
            $this->restoreIsolation();
            throw $failure;
        }
    }

    public function commit(): void
    {
        try {
            $this->connection->commit();
        } finally {
            if (!$this->isTransactionActive()) {
                $this->restoreIsolation();
            }
        }
    }

    public function rollBack(): void
    {
        try {
            $this->connection->rollBack();
        } finally {
            $this->restoreIsolation();
        }
    }

    public function setRollbackOnly(): void
    {
        $this->connection->setRollbackOnly();
    }

    private function restoreIsolation(): void
    {
        if (null !== $this->previousIsolation) {
            $previous = $this->previousIsolation;
            $this->previousIsolation = null;
            $this->connection->setTransactionIsolation($previous);
        }
    }
}
