<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

abstract class PostgresProjectionTestCase extends ProjectionTestCase
{
    protected function postgresDsn(): string
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN for Postgres projection guarantees.');
        }

        return $dsn;
    }
}
