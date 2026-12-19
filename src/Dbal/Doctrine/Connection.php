<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\TransactionIsolationLevel;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Internal\Completed as Immediate;
use Ultra\Dbal\Internal\Connection as BaseConnection;
use Ultra\Dbal\Sql;
use Ultra\Postgres\PostgresException;

/** @extends BaseConnection<Pipeline> */
final class Connection extends BaseConnection
{
    public function __construct(
        private readonly Doctrine $connection,
        ?TransactionIsolationLevel $isolationLevel = null,
    ) {
        parent::__construct(new TransactionManager($connection, $isolationLevel, translateExceptions: true));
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

    public function query(string $sql, array $params = []): Future
    {
        if (null !== $this->session->pipeline) {
            return $this->session->pipeline->submit(fn() => $this->read($sql, $params));
        }
        return new Immediate($this->read($sql, $params));
    }

    /** @param list<mixed> $params */
    private function read(string $sql, array $params): Result
    {
        try {
            return new Result($this->connection->executeQuery($sql, Sql::parameters($params), self::types($params)));
        } catch (DriverException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): Future
    {
        if (null !== $this->session->pipeline) {
            return $this->session->pipeline->submit(fn() => $this->write($sql, $params));
        }
        return new Immediate($this->write($sql, $params));
    }

    /** @param list<mixed> $params */
    private function write(string $sql, array $params): int
    {
        try {
            return (int) $this->connection->executeStatement($sql, Sql::parameters($params), self::types($params));
        } catch (DriverException $error) {
            throw self::failure($error, $sql, $params);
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

    protected function openPipeline(callable $work): mixed
    {
        return $this->session->run(new Pipeline($this->connection), $work);
    }

    /**
     * @param list<mixed> $params
     * @return array<non-negative-int, ParameterType>
     */
    private static function types(array $params): array
    {
        $types = [];
        foreach ($params as $index => $value) {
            if (is_bool($value)) {
                $types[$index] = ParameterType::BOOLEAN;
            } elseif (is_int($value)) {
                $types[$index] = ParameterType::INTEGER;
            } elseif (null === $value) {
                $types[$index] = ParameterType::NULL;
            }
        }
        return $types;
    }
}
