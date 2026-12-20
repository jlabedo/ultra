<?php

declare(strict_types=1);

namespace Ultra\Postgres_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Postgres\Internal\AbstractSession;
use Ultra\Postgres\Internal\Client;
use Ultra\Postgres\Internal\NativePipeline;
use Ultra\Postgres\PostgresException;

/** @extends AbstractSession<Result> */
final class Connection extends AbstractSession
{
    /** A pipeline size opts into native execution on the Ultra driver, bypassing Doctrine middleware. */
    public function __construct(
        private readonly Doctrine $connection,
        ?TransactionIsolationLevel $isolationLevel = null,
        public readonly ?int $pipelineSize = null,
    ) {
        parent::__construct(
            new TransactionManager($connection, $isolationLevel, translateExceptions: true),
            null === $pipelineSize
                ? new Pipeline($connection)
                : new NativePipeline(static fn(): Client => self::borrow($connection), $pipelineSize),
        );
    }

    /** Resolve the current client after a Doctrine reconnect. Doctrine still owns the transaction. */
    private static function borrow(Doctrine $connection): Client
    {
        try {
            $client = $connection->getNativeConnection();
        } catch (DriverException $error) {
            throw self::failure($error);
        }
        if (!$client instanceof Client) {
            throw new \LogicException('Pipelining requires the Ultra PostgreSQL DBAL driver.');
        }

        return $client;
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
    public static function failure(DriverException $error, ?string $sql = null, array $params = []): PostgresException
    {
        // The optional Ultra driver preserves PostgreSQL diagnostics behind Doctrine's driver exception.
        $native = $error->getPrevious()?->getPrevious();

        return PostgresException::fromSqlState(
            $error->getMessage(),
            $error->getSQLState(),
            $native instanceof PostgresException ? $native->fields : [],
            previous: $error,
        )->withQuery($sql, $params);
    }
}
