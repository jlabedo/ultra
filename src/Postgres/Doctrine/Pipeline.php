<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Connection as DbalConnection;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;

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

    /**
     * Native parameters and results bypass DBAL conversions and middleware.
     *
     * @param list<array{string, list<mixed>}> $queries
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
            throw $this->connection->convertExceptionDuringQuery($exception, $sql, $params);
        }
    }
}
