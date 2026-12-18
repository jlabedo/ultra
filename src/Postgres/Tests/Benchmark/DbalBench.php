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

    public function verify(): void
    {
        if (range(1, 100) !== $this->values) {
            throw new RuntimeException('Expected exactly 100 ordered integer results.');
        }
    }
}
