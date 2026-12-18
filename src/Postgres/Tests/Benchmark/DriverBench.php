<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests\Benchmark;

use PDO;
use Pdo\Pgsql;
use PDOStatement;
use PhpBench\Attributes as Bench;
use RuntimeException;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Statement;
use Ultra\Testing\PostgresConnectionSupport;

#[Bench\BeforeMethods('prepare')]
#[Bench\AfterMethods('verify')]
#[Bench\Warmup(2)]
final class DriverBench
{
    private Connection $connection;
    private Statement $statement;
    private PDOStatement $pdoStatement;
    private array $batch = [];
    private array $values = [];

    public function prepare(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $this->connection = new Connection($dsn);
        $this->statement = $this->connection->prepare('SELECT ?::integer');
        foreach (range(1, 100) as $value) {
            $this->batch[] = [$this->statement, [$value]];
        }
    }

    public function preparePdo(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $pdo = PostgresConnectionSupport::connection($dsn)->getNativeConnection();
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('The PDO baseline requires a pdo-pgsql DSN.');
        }
        $pdo->setAttribute(Pgsql::ATTR_DISABLE_PREPARES, false);
        $this->pdoStatement = $pdo->prepare('SELECT ?::integer');
    }

    public function benchFirstExecution(): void
    {
        $this->values = [];
        foreach ($this->batch as [, $params]) {
            $statement = $this->connection->prepare('SELECT ?::integer');
            $statement->execute($params);
            $this->values[] = $statement->fetchColumn();
        }
    }

    public function benchSerial(): void
    {
        $this->serial($this->statement);
    }

    private function serial(Statement|PDOStatement $statement): void
    {
        $this->values = [];
        foreach ($this->batch as [, $params]) {
            $statement->execute($params);
            $this->values[] = $statement->fetchColumn();
        }
    }

    #[Bench\BeforeMethods('preparePdo')]
    public function benchPdoSerial(): void
    {
        $this->serial($this->pdoStatement);
    }

    public function benchPipeline(): void
    {
        $this->values = [];
        foreach ($this->connection->pipeline($this->batch) as $result) {
            $this->values[] = $result->fetchColumn();
        }
    }

    public function verify(): void
    {
        if (range(1, 100) !== $this->values) {
            throw new RuntimeException('Expected exactly 100 ordered integer results.');
        }
    }
}
