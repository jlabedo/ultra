<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Shares a DBAL transaction and optionally overrides isolation for transactions it owns. */
final readonly class DbalTransactionManager implements TransactionManager
{
    public function __construct(
        private Connection $connection,
        private ?TransactionIsolationLevel $isolationLevel = null,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->connection->isTransactionActive();
    }

    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        if ($this->isTransactionActive()) {
            if (TransactionMode::Own === $mode) {
                throw new \LogicException('The transaction manager must own its database transaction.');
            }

            try {
                return $callback();
            } catch (\Throwable $exception) {
                if ($this->isTransactionActive()) {
                    $this->connection->setRollbackOnly();
                }

                throw $exception;
            }
        }

        if (TransactionMode::JoinIfActive === $mode) {
            return $callback();
        }

        $previousIsolation = $this->connection->getTransactionIsolation();
        $overrideIsolation = null !== $this->isolationLevel && $this->isolationLevel !== $previousIsolation;
        try {
            if ($overrideIsolation) {
                $this->connection->setTransactionIsolation($this->isolationLevel);
            }

            $this->connection->beginTransaction();
            try {
                $result = $callback();
                $this->connection->commit();

                return $result;
            } catch (\Throwable $exception) {
                if ($this->isTransactionActive()) {
                    $this->connection->rollBack();
                }

                throw $exception;
            }
        } finally {
            if ($overrideIsolation) {
                $this->connection->setTransactionIsolation($previousIsolation);
            }
        }
    }
}
