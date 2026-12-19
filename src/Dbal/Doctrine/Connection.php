<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LogicException;
use Ultra\Dbal\Connection as Contract;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Internal\Atomic;
use Ultra\Dbal\Sql;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;

final class Connection implements Contract
{
    private readonly DbalTransactionManager $transactions;
    private bool $busy = false;

    public function __construct(
        private readonly Doctrine $connection,
    ) {
        $this->transactions = new DbalTransactionManager($connection, convertException: self::failure(...));
    }

    public function transactions(): TransactionManager
    {
        return $this->transactions;
    }

    public function atomic(callable $work): mixed
    {
        $this->assertAvailable();
        return Atomic::run($this, $work);
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->assertAvailable();
        try {
            return new Result($this->connection->executeQuery($sql, Sql::parameters($params)));
        } catch (DriverException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->assertAvailable();
        try {
            return (int) $this->connection->executeStatement($sql, Sql::parameters($params));
        } catch (DriverException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    /** @param list<mixed> $params */
    private static function failure(DriverException $error, ?string $sql = null, array $params = []): DatabaseException
    {
        // The optional Ultra driver preserves PostgreSQL diagnostics behind Doctrine's driver exception.
        $native = $error->getPrevious()?->getPrevious();

        return DatabaseException::fromSqlState(
            $error->getSQLState(),
            $sql,
            $params,
            $error,
            $native instanceof PostgresException ? $native->fields['n'] ?? null : null,
        );
    }

    public function pipeline(callable $work): mixed
    {
        $this->assertAvailable();
        if (!$this->transactions->isTransactionActive()) {
            throw new LogicException('A pipeline requires an active transaction.');
        }
        // A private executor keeps using the very same Doctrine session and middleware.
        $pipeline = new Pipeline(clone $this);
        $this->busy = true;
        try {
            $value = $work($pipeline);
            $pipeline->synchronize();

            return $value;
        } finally {
            $pipeline->close();
            $this->busy = false;
        }
    }

    private function assertAvailable(): void
    {
        if ($this->busy) {
            throw new LogicException('Connection is busy.');
        }
        // Platform discovery can open the session. Keep construction and offline tooling lazy.
        try {
            $platform = $this->connection->getDatabasePlatform();
        } catch (DriverException $error) {
            throw self::failure($error);
        }
        if (!$platform instanceof PostgreSQLPlatform) {
            throw new \InvalidArgumentException('Ultra DBAL requires PostgreSQL.');
        }
    }
}
