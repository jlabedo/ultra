<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests\Benchmark;

use Doctrine\DBAL\Connection;
use PhpBench\Attributes as Bench;
use RuntimeException;
use Ultra\Testing\PostgresConnectionSupport;

#[Bench\AfterMethods('verify')]
#[Bench\Warmup(2)]
final class DbalBench
{
    private Connection $db;
    private array $values = [];
    private array $expected = [];

    public function connectUltra(): void
    {
        $this->connect('ultra-pgsql');
    }

    public function connectPdo(): void
    {
        $this->connect('pdo-pgsql');
    }

    private function connect(string $driver): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        $this->db = PostgresConnectionSupport::connection($driver . substr($dsn, strpos($dsn, '://')));
        $this->db->getNativeConnection();
        $this->expected = range(1, 100);
    }

    #[Bench\BeforeMethods('connectUltra')]
    public function benchUltra(): void
    {
        $this->reads();
    }

    #[Bench\BeforeMethods('connectPdo')]
    public function benchPdo(): void
    {
        $this->reads();
    }

    private function reads(): void
    {
        $this->values = [];
        for ($i = 1; $i <= 100; ++$i) {
            $this->values[] = $this->db->fetchOne('SELECT ?::integer', [$i]);
        }
    }

    public function prepareAlternating(): void
    {
        for ($i = 1; $i <= 100; ++$i) {
            $this->expected[$i - 1] = 0 === ($i % 2) ? (string) $i : $i;
        }
    }

    #[Bench\BeforeMethods(['connectUltra', 'prepareAlternating'])]
    public function benchUltraAlternating(): void
    {
        $this->alternating();
    }

    #[Bench\BeforeMethods(['connectPdo', 'prepareAlternating'])]
    public function benchPdoAlternating(): void
    {
        $this->alternating();
    }

    private function alternating(): void
    {
        $this->values = [];
        for ($i = 1; $i <= 100; ++$i) {
            $sql = 0 === ($i % 2) ? 'SELECT ?::text AS b' : 'SELECT ?::integer AS a';
            $this->values[] = $this->db->fetchOne($sql, [$i]);
        }
    }

    public function verify(): void
    {
        if ($this->expected !== $this->values) {
            throw new RuntimeException('Unexpected DBAL result order, value or type.');
        }
    }
}
