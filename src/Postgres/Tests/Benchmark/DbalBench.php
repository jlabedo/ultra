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
    private const string ROWS = <<<'SQL'
        SELECT n AS id, 'item-' || n AS label, n % 2 = 0 AS active,
               n::bigint * 1000 AS amount, 123.450::numeric AS price, NULLIF(n, 2) AS score
        FROM generate_series(1, ?::integer) n
        SQL;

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

    private function expectedRows(): array
    {
        $rows = [];
        for ($i = 1; $i <= 32; ++$i) {
            $rows[] = [
                'id' => $i,
                'label' => 'item-' . $i,
                'active' => 0 === ($i % 2),
                'amount' => $i * 1000,
                'price' => '123.450',
                'score' => 2 === $i ? null : $i,
            ];
        }

        return $rows;
    }

    public function prepareAssociative(): void
    {
        $this->expected = array_fill(0, 100, $this->expectedRows());
    }

    public function prepareNumeric(): void
    {
        $this->expected = array_fill(0, 100, array_map(array_values(...), $this->expectedRows()));
    }

    #[Bench\BeforeMethods(['connectUltra', 'prepareAssociative'])]
    public function benchUltraAssociative(): void
    {
        $this->associative();
    }

    #[Bench\BeforeMethods(['connectPdo', 'prepareAssociative'])]
    public function benchPdoAssociative(): void
    {
        $this->associative();
    }

    private function associative(): void
    {
        $this->values = [];
        for ($i = 0; $i < 100; ++$i) {
            $this->values[] = $this->db->fetchAllAssociative(self::ROWS, [32]);
        }
    }

    #[Bench\BeforeMethods(['connectUltra', 'prepareNumeric'])]
    public function benchUltraNumeric(): void
    {
        $this->numeric();
    }

    #[Bench\BeforeMethods(['connectPdo', 'prepareNumeric'])]
    public function benchPdoNumeric(): void
    {
        $this->numeric();
    }

    private function numeric(): void
    {
        $this->values = [];
        for ($i = 0; $i < 100; ++$i) {
            $this->values[] = $this->db->fetchAllNumeric(self::ROWS, [32]);
        }
    }

    public function verify(): void
    {
        if ($this->expected !== $this->values) {
            throw new RuntimeException('Unexpected DBAL result order, value or type.');
        }
    }
}
