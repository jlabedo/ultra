<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use LogicException;
use Ultra\Postgres\Connection;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/** @internal The standalone adapter owns rollback-only state for its session. */
final class Transactions implements TransactionManager
{
    use ManagesTransactions;

    private bool $rollbackOnly = false;

    public function __construct(
        private readonly Connection $client,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->client->inTransaction();
    }

    public function beginTransaction(): void
    {
        $this->client->beginTransaction();
        $this->rollbackOnly = false;
    }

    public function commit(): void
    {
        if ($this->rollbackOnly) {
            throw new LogicException('The transaction is marked rollback-only.');
        }
        $this->client->commit();
    }

    public function rollBack(): void
    {
        $this->client->rollBack();
        $this->rollbackOnly = false;
    }

    public function setRollbackOnly(): void
    {
        if (!$this->isTransactionActive()) {
            throw new LogicException('No active transaction.');
        }
        $this->rollbackOnly = true;
    }
}
