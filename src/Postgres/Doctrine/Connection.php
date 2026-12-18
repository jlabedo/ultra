<?php

declare(strict_types=1);

namespace Ultra\Postgres_DBAL;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Exception\NoIdentityValue;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;

/** @internal */
final readonly class Connection implements DriverConnection
{
    public function __construct(
        private Client $client,
    ) {}

    public function getNativeConnection(): Client
    {
        return $this->client;
    }

    public function getServerVersion(): string
    {
        return (string) $this->client->parameterStatus('server_version');
    }

    public function prepare(string $sql): Statement
    {
        try {
            return new Statement($this->client->prepare($sql));
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }

    public function query(string $sql): Result
    {
        try {
            return new Result($this->client->query($sql));
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }

    public function quote(string $value): string
    {
        return $this->client->quote($value);
    }

    public function exec(string $sql): int
    {
        try {
            return $this->client->exec($sql);
        } catch (PostgresException $error) {
            throw new Exception($error);
        }
    }

    public function lastInsertId(): string
    {
        try {
            return $this->client->lastInsertId();
        } catch (PostgresException $error) {
            if ('55000' === $error->sqlState) {
                throw NoIdentityValue::new($error);
            }

            throw new Exception($error);
        }
    }

    public function beginTransaction(): void
    {
        $this->exec('BEGIN');
    }

    public function commit(): void
    {
        $this->exec('COMMIT');
    }

    public function rollBack(): void
    {
        $this->exec('ROLLBACK');
    }
}
