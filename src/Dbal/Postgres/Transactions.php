<?php

declare(strict_types=1);

namespace Ultra\Dbal_Postgres;

use LogicException;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/** @internal The standalone adapter owns rollback-only state for its session. */
final class Transactions implements TransactionManager
{
    use ManagesTransactions;

    private bool $rollbackOnly = false;

    public function __construct(
        private readonly Client $client,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->client->inTransaction();
    }

    public function beginTransaction(): void
    {
        try {
            $this->client->beginTransaction();
        } catch (PostgresException $error) {
            throw Connection::failure($error, null, []);
        }
        $this->rollbackOnly = false;
    }

    public function commit(): void
    {
        if ($this->rollbackOnly) {
            throw new LogicException('The transaction is marked rollback-only.');
        }
        try {
            $this->client->commit();
        } catch (PostgresException $error) {
            throw Connection::failure($error, null, []);
        }
    }

    public function rollBack(): void
    {
        try {
            $this->client->rollBack();
        } catch (PostgresException $error) {
            throw Connection::failure($error, null, []);
        }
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
