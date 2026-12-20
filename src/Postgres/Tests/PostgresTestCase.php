<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use PHPUnit\Framework\TestCase;
use Ultra\Postgres\Internal\Client;

abstract class PostgresTestCase extends TestCase
{
    protected Client $db {
        get => $this->db ??= new Client($this->dsn);
    }
    protected string $dsn;

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run the driver guarantees.');
        }
        $this->dsn = $dsn;
    }
}
