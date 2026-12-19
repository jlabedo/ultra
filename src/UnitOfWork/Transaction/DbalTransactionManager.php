<?php

declare(strict_types=1);

namespace Ultra\Transaction;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\TransactionIsolationLevel;

/** Shares a DBAL transaction and optionally overrides isolation for transactions it owns. */
final class DbalTransactionManager implements TransactionManager
{
    use ControlsTransactions;
    use ManagesTransactions;

    private ?TransactionIsolationLevel $previousIsolation = null;

    /** @param null|Closure(DriverException): \Throwable $convertException Applied only to transaction control. */
    public function __construct(
        public readonly Connection $connection,
        private readonly ?TransactionIsolationLevel $isolationLevel = null,
        private readonly ?Closure $convertException = null,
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
        $this->control(fn() => $this->convert($this->beginWithIsolation(...)));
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
        $this->control(function (): void {
            try {
                $this->convert($this->connection->commit(...));
            } finally {
                if (!$this->isTransactionActive()) {
                    $this->restoreIsolation();
                }
            }
        });
    }

    public function rollBack(): void
    {
        $this->control(function (): void {
            try {
                $this->convert($this->connection->rollBack(...));
            } finally {
                $this->restoreIsolation();
            }
        }, rollback: true);
    }

    public function setRollbackOnly(): void
    {
        $this->convert($this->connection->setRollbackOnly(...));
    }

    /** @param Closure(): void $operation */
    private function convert(Closure $operation): void
    {
        if (null === $this->convertException) {
            $operation();
            return;
        }

        try {
            $operation();
        } catch (DriverException $error) {
            throw ($this->convertException)($error);
        } catch (NoActiveTransaction|CommitFailedRollbackOnly $error) {
            throw new \LogicException($error->getMessage(), previous: $error);
        }
    }

    private function restoreIsolation(): void
    {
        if (null !== $this->previousIsolation) {
            $previous = $this->previousIsolation;
            $this->previousIsolation = null;
            $this->convert(fn() => $this->connection->setTransactionIsolation($previous));
        }
    }
}
