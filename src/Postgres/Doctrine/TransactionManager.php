<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager as Contract;

/** Shares a DBAL transaction and optionally overrides isolation for transactions it owns. */
final class TransactionManager implements Contract
{
    use ManagesTransactions;

    private ?TransactionIsolationLevel $previousIsolation = null;

    public function __construct(
        public readonly Doctrine $connection,
        private readonly ?TransactionIsolationLevel $isolationLevel = null,
        private readonly bool $translateExceptions = false,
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
        $this->control($this->beginWithIsolation(...));
    }

    private function beginWithIsolation(): void
    {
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
            $this->control($this->connection->commit(...));
        } finally {
            if (!$this->isTransactionActive()) {
                $this->restoreIsolation();
            }
        }
    }

    public function rollBack(): void
    {
        try {
            $this->control($this->connection->rollBack(...));
        } finally {
            $this->restoreIsolation();
        }
    }

    public function setRollbackOnly(): void
    {
        $this->control($this->connection->setRollbackOnly(...));
    }

    /** @param Closure(): void $operation */
    private function control(Closure $operation): void
    {
        if ($this->translateExceptions) {
            Connection::control($operation);
        } else {
            $operation();
        }
    }

    private function restoreIsolation(): void
    {
        if (null !== $this->previousIsolation) {
            $previous = $this->previousIsolation;
            $this->previousIsolation = null;
            $this->control(fn() => $this->connection->setTransactionIsolation($previous));
        }
    }
}
