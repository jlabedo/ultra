<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use PHPUnit\Framework\TestCase;
use Ultra\Postgres\Connection;

abstract class PostgresTestCase extends TestCase
{
    protected Connection $db;
    protected string $dsn;

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run the driver guarantees.');
        }
        $this->dsn = $dsn;
        $this->db = new Connection($dsn);
    }
}
