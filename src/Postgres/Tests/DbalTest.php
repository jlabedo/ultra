<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres_DBAL\Driver;
use Ultra\Testing\PostgresConnectionSupport;

final class DbalTest extends PostgresTestCase
{
    public function test_native_pipeline_uses_the_same_session_and_transaction_as_dbal(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        self::assertSame(Driver::class, PostgresConnectionSupport::driverName($dbal));
        $native = $dbal->getNativeConnection();
        self::assertInstanceOf(Connection::class, $native);
        $dbal->executeStatement('CREATE TEMP TABLE transfer (id serial PRIMARY KEY, payload bytea)');
        $dbal->beginTransaction();
        $dbal->insert('transfer', ['payload' => "\0\xff"], ['payload' => ParameterType::BINARY]);
        self::assertSame('1', $dbal->lastInsertId());
        [$result] = $native->pipeline(['SELECT payload FROM transfer']);
        self::assertSame("\0\xff", $result->fetchColumn());
        try {
            $dbal->executeStatement('INSERT INTO transfer (id) VALUES (?)', [1]);
            self::fail('Expected unique violation.');
        } catch (UniqueConstraintViolationException $error) {
            self::assertSame('23505', $error->getSQLState());
        }
        $dbal->rollBack();
        self::assertSame([], $dbal->fetchAllAssociative('TABLE transfer'));
    }

    public function test_identical_sql_keeps_separate_bindings_and_converts_each_value_at_execution(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $sql = 'SELECT :n::int + :n, :flag::bool, :payload::bytea, :label::text';
        $first = $dbal->prepare($sql);
        $second = $dbal->prepare($sql);
        $first->bindValue('label', 'ignored', ParameterType::NULL);
        $first->bindValue('flag', false, ParameterType::BOOLEAN);
        $first->bindValue('payload', "\0\xff", ParameterType::BINARY);
        $first->bindValue('n', '12', ParameterType::INTEGER);
        $second->bindValue('n', 3);
        $second->bindValue('payload', null, ParameterType::LARGE_OBJECT);
        $second->bindValue('label', 'other');
        $second->bindValue('flag', true, ParameterType::BOOLEAN);

        self::assertSame([6, true, null, 'other'], $second->executeQuery()->fetchNumeric());
        self::assertSame([24, false, "\0\xff", null], $first->executeQuery()->fetchNumeric());
        $first->bindValue('n', 5);
        self::assertSame(10, $first->executeQuery()->fetchOne());
    }

    public function test_reexecuting_a_prepared_statement_preserves_earlier_results(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $statement = $dbal->prepare('SELECT :value::boolean AS flag');
        $statement->bindValue('value', false, ParameterType::BOOLEAN);
        $first = $statement->executeQuery();
        self::assertSame(0, $dbal->fetchOne('SELECT count(*) FROM pg_prepared_statements'));
        $statement->bindValue('value', true, ParameterType::BOOLEAN);
        $second = $statement->executeQuery();
        self::assertSame([true], $second->fetchFirstColumn());
        self::assertSame(['flag' => false], $first->fetchAssociative());
    }
}
