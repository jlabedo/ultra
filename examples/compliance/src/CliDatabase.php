<?php

declare(strict_types=1);

namespace ComplianceExample;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

final class CliDatabase
{
    public static function connect(): Connection
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            $dsn = 'pdo-pgsql://ultra:ultra@127.0.0.1:55432/ultra_test';
        }

        return DriverManager::getConnection(new DsnParser(['postgres' => 'pdo_pgsql'])->parse($dsn));
    }

    public static function schema(): string
    {
        $schema = getenv('ULTRA_COMPLIANCE_SCHEMA');

        return false === $schema || '' === $schema ? 'compliance' : $schema;
    }

    public static function selectSchema(Connection $connection, string $schema): void
    {
        $connection->executeStatement('SET search_path TO ' . $connection->quoteSingleIdentifier($schema));
        if ($schema !== $connection->fetchOne('SELECT current_schema()')) {
            throw new \RuntimeException(sprintf(
                'Cannot use schema "%s". Run bin/console compliance:setup first.',
                $schema,
            ));
        }
    }
}
