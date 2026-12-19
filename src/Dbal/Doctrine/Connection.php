<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Internal\Connection as BaseConnection;
use Ultra\Postgres\PostgresException;

final class Connection extends BaseConnection
{
    public function __construct(
        private readonly Doctrine $connection,
        ?TransactionIsolationLevel $isolationLevel = null,
    ) {
        parent::__construct(
            new TransactionManager($connection, $isolationLevel, translateExceptions: true),
            new Pipeline($connection),
        );
    }

    protected function createSavepoint(string $name): void
    {
        self::control(fn() => $this->connection->createSavepoint($name));
    }

    protected function rollbackSavepoint(string $name): void
    {
        self::control(fn() => $this->connection->rollbackSavepoint($name));
    }

    protected function releaseSavepoint(string $name): void
    {
        self::control(fn() => $this->connection->releaseSavepoint($name));
    }

    /**
     * @internal Translate only driver commands, never the application's callback.
     * @param Closure(): void $operation
     */
    public static function control(Closure $operation): void
    {
        try {
            $operation();
        } catch (DriverException $error) {
            throw self::failure($error);
        } catch (NoActiveTransaction|CommitFailedRollbackOnly $error) {
            throw new \LogicException($error->getMessage(), previous: $error);
        }
    }

    /**
     * @internal
     * @param list<mixed> $params
     */
    public static function failure(DriverException $error, ?string $sql = null, array $params = []): DatabaseException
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
}
