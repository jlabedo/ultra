<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests\Benchmark;

use PDO;
use Pdo\Pgsql;
use PDOStatement;
use PhpBench\Attributes as Bench;
use RuntimeException;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Result;
use Ultra\Postgres\Statement;
use Ultra\Testing\PostgresConnectionSupport;

#[Bench\BeforeMethods('prepare')]
#[Bench\AfterMethods('verify')]
#[Bench\Warmup(2)]
final class DriverBench
{
    private const string SELECT_COLUMNS = 'SELECT n::text, n, n + 1, n + 2, n + 3 FROM generate_series(1, ?::integer) n';

    private Connection $connection;
    private Statement $statement;
    private PDOStatement $pdoStatement;
    private array $batch = [];
    private array $values = [];
    private array $expected = [];

    public function prepare(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $this->connection = new Connection($dsn);
        $this->statement = $this->connection->prepare('SELECT ?::integer');
        $this->expected = range(1, 100);
        foreach ($this->expected as $value) {
            $this->batch[] = [$this->statement, [$value]];
        }
    }

    public function preparePdo(): void
    {
        $this->pdoStatement = $this->pdo()->prepare('SELECT ?::integer');
    }

    private function pdo(): PDO
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $pdo = PostgresConnectionSupport::connection($dsn)->getNativeConnection();
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('The PDO baseline requires a pdo-pgsql DSN.');
        }
        $pdo->setAttribute(Pgsql::ATTR_DISABLE_PREPARES, false);

        return $pdo;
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

    public function prepareRows(): void
    {
        $this->statement = $this->connection->prepare('SELECT generate_series(1, ?::integer)');
        $this->expected = array_fill(0, 100, range(1, 32));
    }

    public function preparePdoRows(): void
    {
        $this->pdoStatement = $this->pdo()->prepare('SELECT generate_series(1, ?::integer)');
        $this->expected = array_fill(0, 100, range(1, 32));
    }

    #[Bench\BeforeMethods('prepareRows')]
    public function benchRows(): void
    {
        $this->rows($this->statement, Result::FETCH_COLUMN);
    }

    #[Bench\BeforeMethods('preparePdoRows')]
    public function benchPdoRows(): void
    {
        $this->rows($this->pdoStatement, Result::FETCH_COLUMN);
    }

    public function prepareSelectedColumn(): void
    {
        $this->statement = $this->connection->prepare(self::SELECT_COLUMNS);
        $this->statement->setFetchMode(Result::FETCH_COLUMN, 1);
        $this->expected = array_fill(0, 100, range(1, 32));
    }

    public function preparePdoSelectedColumn(): void
    {
        $this->pdoStatement = $this->pdo()->prepare(self::SELECT_COLUMNS);
        $this->pdoStatement->setFetchMode(PDO::FETCH_COLUMN, 1);
        $this->expected = array_fill(0, 100, range(1, 32));
    }

    #[Bench\BeforeMethods('prepareSelectedColumn')]
    public function benchSelectedColumn(): void
    {
        $this->rows($this->statement);
    }

    #[Bench\BeforeMethods('preparePdoSelectedColumn')]
    public function benchPdoSelectedColumn(): void
    {
        $this->rows($this->pdoStatement);
    }

    private function rows(Statement|PDOStatement $statement, int $mode = 0): void
    {
        $this->values = [];
        for ($i = 0; $i < 100; ++$i) {
            $statement->execute([32]);
            $this->values[] = $statement->fetchAll($mode);
        }
    }

    public function benchPipeline(): void
    {
        $this->values = [];
        foreach ($this->connection->pipeline($this->batch) as $result) {
            $this->values[] = $result->fetchColumn();
        }
    }

    /** @return iterable<string, array{bytes: int}> */
    public function payloadSizes(): iterable
    {
        foreach ([15, 17, 256, 1024] as $kib) {
            yield $kib . 'KiB' => ['bytes' => $kib * 1024];
        }
    }

    /** @param array{bytes: int} $params */
    public function preparePayload(array $params): void
    {
        $this->batch = [
            [$this->statement, [1]],
            ['SELECT octet_length(?::text)', [str_repeat('y', $params['bytes'])]],
        ];
        $this->expected = [1, $params['bytes']];
    }

    #[Bench\ParamProviders('payloadSizes')]
    #[Bench\BeforeMethods('preparePayload')]
    public function benchPipelinePayload(): void
    {
        $this->benchPipeline();
    }

    public function verify(): void
    {
        if ($this->expected !== $this->values) {
            throw new RuntimeException('Unexpected PostgreSQL benchmark results.');
        }
    }
}
