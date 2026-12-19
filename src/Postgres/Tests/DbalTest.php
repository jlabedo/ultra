<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Ultra\Dbal\Pipeline as Commands;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres_DBAL\Driver;
use Ultra\Postgres_DBAL\Pipeline;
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

    public function test_borrowed_connection_follows_doctrine_reconnections_and_transaction_boundaries(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $borrowed = new Pipeline($dbal)->connection();
        $pid = $borrowed->query('SELECT pg_backend_pid()')->fetchOne();
        $dbal->close();
        $dbal->executeStatement('CREATE TEMP TABLE transfer (id int)');
        $current = $dbal->fetchOne('SELECT pg_backend_pid()');
        self::assertNotSame($pid, $current);
        self::assertSame($current, $borrowed->query('SELECT pg_backend_pid()')->fetchOne());

        $dbal->beginTransaction();
        self::assertTrue($borrowed->transactions()->isTransactionActive());
        $borrowed->pipeline(static fn(Commands $pipe) => $pipe->execute('INSERT INTO transfer VALUES (?)', [42]));
        self::assertSame(42, $dbal->fetchOne('TABLE transfer'));
        $dbal->rollBack();
        self::assertFalse($borrowed->transactions()->isTransactionActive());
        self::assertSame([], $borrowed->query('TABLE transfer')->fetchAllNumeric());
    }

    public function test_pipeline_translates_immediate_and_deferred_errors_with_the_failing_query_when_known(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $pipeline = new Pipeline($dbal);
        $dbal->executeStatement('CREATE TEMP TABLE pending (id int UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        $insert = 'INSERT INTO pending VALUES (?)';
        try {
            $pipeline->execute([[$insert, [1]], [$insert, [1]]]);
            self::fail('The deferred constraint must fail at Sync.');
        } catch (UniqueConstraintViolationException $error) {
            self::assertNull($error->getQuery());
            self::assertSame([1, 1], Pipeline::completedRowCounts($error));
        }

        $dbal->beginTransaction();
        try {
            $dbal->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
            $prepared = $pipeline->client()->prepare($insert);
            $pipeline->execute([[$prepared, [2]], [$prepared, [2]]]);
            self::fail('The immediate constraint must fail on the second insert.');
        } catch (UniqueConstraintViolationException $error) {
            self::assertSame([1], Pipeline::completedRowCounts($error));
            self::assertSame($insert, $error->getQuery()->getSQL());
            self::assertSame([2], $error->getQuery()->getParams());
        } finally {
            $dbal->rollBack();
        }
        self::assertSame(0, $pipeline->execute([['SELECT count(*) FROM pending', []]])[0]->fetchColumn());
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

    public function test_alternating_column_types_and_freeing_a_cursor_preserve_unread_results(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $integers = 'SELECT generate_series(1, ?::integer) AS value';
        $text = 'SELECT ?::text AS value';
        $first = $dbal->executeQuery($integers, [3]);
        self::assertSame(1, $first->fetchOne());
        self::assertSame('2', $dbal->fetchOne($text, [2]));

        $second = $dbal->executeQuery($integers, [5]);
        self::assertSame(5, $second->rowCount());
        self::assertSame(['value' => 1], $second->fetchAssociative());
        $second->free();
        self::assertFalse($second->fetchOne());
        self::assertSame('4', $dbal->fetchOne($text, [4]));
        self::assertSame([2, 3], $first->fetchFirstColumn());
        self::assertSame([], $dbal->fetchFirstColumn($integers, [0]));
    }

    public function test_bulk_fetch_resumes_after_partial_reads_and_keeps_each_result_layout(): void
    {
        $dbal = DriverManager::getConnection(['driverClass' => Driver::class, ...Startup::options($this->dsn)]);
        $sql = <<<'SQL'
            SELECT n AS id, NULLIF(n, 2)::text AS label, n % 2 = 0 AS active,
                   2.5::float8 AS ratio, decode('00ff', 'hex') AS payload, 1.230::numeric AS price
            FROM generate_series(1, ?::integer) AS n
            SQL;
        $first = $dbal->executeQuery($sql, [3]);
        self::assertSame([1, '1', false, 2.5, "\0\xff", '1.230'], $first->fetchNumeric());
        $second = $dbal->executeQuery($sql, [2]);
        self::assertSame(1, $second->fetchAssociative()['id']);
        self::assertSame([[2, null, true, 2.5, "\0\xff", '1.230']], $second->fetchAllNumeric());
        self::assertSame(
            [
                [
                    'id' => 2,
                    'label' => null,
                    'active' => true,
                    'ratio' => 2.5,
                    'payload' => "\0\xff",
                    'price' => '1.230',
                ],
                [
                    'id' => 3,
                    'label' => '3',
                    'active' => false,
                    'ratio' => 2.5,
                    'payload' => "\0\xff",
                    'price' => '1.230',
                ],
            ],
            $first->fetchAllAssociative(),
        );
        self::assertFalse($first->fetchAssociative());
        self::assertSame([], $second->fetchAllNumeric());
        self::assertSame([], $dbal->fetchAllAssociative($sql, [0]));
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
