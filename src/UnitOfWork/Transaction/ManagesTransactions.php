<?php

declare(strict_types=1);

namespace Ultra\Transaction;

/** @phpstan-require-implements TransactionManager */
trait ManagesTransactions
{
    public function transactional(callable $callback, TransactionMode $mode = TransactionMode::Own): mixed
    {
        if ($this->isTransactionActive()) {
            if (TransactionMode::Own === $mode) {
                throw new \LogicException('The transaction manager must own its transaction.');
            }

            try {
                return $callback();
            } catch (\Throwable $failure) {
                if ($this->isTransactionActive()) {
                    $this->setRollbackOnly();
                }
                throw $failure;
            }
        }

        if (TransactionMode::JoinIfActive === $mode) {
            return $callback();
        }

        $this->beginTransaction();
        try {
            $result = $callback();
            $this->commit();

            return $result;
        } catch (\Throwable $failure) {
            if ($this->isTransactionActive()) {
                $this->rollBack();
            }
            throw $failure;
        }
    }
}
