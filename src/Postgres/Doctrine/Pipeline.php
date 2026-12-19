<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Exception\DriverException;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal_Postgres\Connection as NativeConnection;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;
use Ultra\Transaction\DbalTransactionManager;

/** Runs native commands on the current DBAL session with DBAL exception translation. */
final readonly class Pipeline
{
    public function __construct(
        private DbalConnection $connection,
    ) {}

    public function client(): Client
    {
        $client = $this->connection->getNativeConnection();
        if (!$client instanceof Client) {
            throw new \LogicException('Pipelining requires the Ultra PostgreSQL DBAL driver.');
        }

        return $client;
    }

    /** Borrow the current session on each operation while Doctrine keeps transaction ownership. */
    public function connection(int $size = NativeConnection::DEFAULT_PIPELINE_SIZE): NativeConnection
    {
        $transactions = new DbalTransactionManager($this->connection, convertException: self::failure(...));

        return new NativeConnection($this->borrow(...), $size, $transactions);
    }

    private function borrow(): Client
    {
        try {
            return $this->client();
        } catch (DriverException $error) {
            throw self::failure($error);
        }
    }

    private static function failure(DriverException $error): DatabaseException
    {
        $native = $error->getPrevious()?->getPrevious();

        return DatabaseException::fromSqlState(
            $error->getSQLState(),
            null,
            [],
            $error,
            $native instanceof PostgresException ? $native->fields['n'] ?? null : null,
        );
    }

    /** @return list<int> Counts for commands completed before the failure, in submission order. */
    public static function completedRowCounts(DriverException $error): array
    {
        $native = $error->getPrevious()?->getPrevious();

        return $native instanceof PostgresException ? $native->completedRowCounts : [];
    }

    /**
     * Native parameters and results bypass DBAL conversions and middleware.
     *
     * @param list<array{string|Statement, list<mixed>}> $queries
     * @return list<Result>
     */
    public function execute(array $queries): array
    {
        try {
            return $this->client()->pipeline($queries);
        } catch (PostgresException $error) {
            $exception = new Exception($error);
            if (null === $error->pipelineIndex) {
                throw $this->connection->convertException($exception);
            }

            [$sql, $params] = $queries[$error->pipelineIndex];
            throw $this->connection->convertExceptionDuringQuery(
                $exception,
                $sql instanceof Statement ? $sql->queryString : $sql,
                $params,
            );
        }
    }
}
