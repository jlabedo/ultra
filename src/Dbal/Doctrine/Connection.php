<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Throwable;
use Ultra\Dbal\Connection as Contract;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Internal\Atomic;
use Ultra\Dbal\Internal\Completed as Immediate;
use Ultra\Dbal\Sql;
use Ultra\Postgres\PostgresException;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;

final class Connection implements Contract
{
    private readonly DbalTransactionManager $transactions;
    private ?Pipeline $pipeline = null;

    public function __construct(
        private readonly Doctrine $connection,
    ) {
        $this->transactions = new DbalTransactionManager($connection, convertException: self::failure(...));
    }

    public ?Throwable $pipelineError {
        get => $this->pipeline?->error;
    }

    public function synchronize(): void
    {
        $this->pipeline?->synchronize();
    }

    public function transactions(): TransactionManager
    {
        return $this->transactions;
    }

    public function atomic(callable $work): mixed
    {
        $this->assertPostgres();
        return Atomic::run($this->transactions, $work, $this->write(...));
    }

    public function query(string $sql, array $params = []): Future
    {
        if (null !== $this->pipeline) {
            return $this->pipeline->submit(fn() => $this->read($sql, $params));
        }
        $this->assertPostgres();
        return new Immediate($this->read($sql, $params));
    }

    /** @param list<mixed> $params */
    private function read(string $sql, array $params): Result
    {
        try {
            return new Result($this->connection->executeQuery($sql, Sql::parameters($params)));
        } catch (DriverException $error) {
            throw self::failure($error, $sql, $params);
        }
    }

    public function execute(string $sql, array $params = []): Future
    {
        if (null !== $this->pipeline) {
            return $this->pipeline->submit(fn() => $this->write($sql, $params));
        }
        $this->assertPostgres();
        return new Immediate($this->write($sql, $params));
    }

    /** @param list<mixed> $params */
    private function write(string $sql, array $params = []): int
    {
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
        if (null !== $this->pipeline) {
            $this->pipeline->assertAvailable();
            return $work();
        }
        $this->assertPostgres();
        $this->pipeline = new Pipeline(deferErrors: !$this->transactions->isTransactionActive());
        try {
            return $this->transactions->withTransactionControl($this->control(...), function () use ($work) {
                $value = $work();
                $this->synchronize();

                return $value;
            });
        } finally {
            $this->pipeline->close();
            $this->pipeline = null;
        }
    }

    /** @param Closure(): void $operation */
    private function control(Closure $operation, bool $rollback): void
    {
        $pipeline = $this->pipeline ?? throw new \LogicException('No pipeline is active.');
        if ($rollback) {
            $pipeline->assertOpen();
        } else {
            $pipeline->synchronize();
        }
        $pipeline->close();
        try {
            $operation();
        } finally {
            // Futures from the preceding transaction keep their own outcome.
            $this->pipeline = new Pipeline(deferErrors: !$this->transactions->isTransactionActive());
        }
    }

    private function assertPostgres(): void
    {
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
