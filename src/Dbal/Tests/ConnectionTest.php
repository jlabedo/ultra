<?php

declare(strict_types=1);

namespace Ultra\Dbal\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ultra\Dbal\Connection;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Pipeline;
use Ultra\Dbal\Result;
use Ultra\Dbal\Sql;
use Ultra\Dbal_Doctrine\Connection as Doctrine;
use Ultra\Dbal_Postgres\Connection as Native;
use Ultra\Postgres\Connection as Client;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Transaction\TransactionMode;

/** Every scenario runs against both adapters on independent PostgreSQL sessions. */
final class ConnectionTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function adapters(): iterable
    {
        yield 'Doctrine' => [false];
        yield 'native' => [true];
    }

    private function connection(bool $native): Connection
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise the DBAL adapters.');
        }

        return $native ? new Native(new Client($dsn)) : new Doctrine(PostgresConnectionSupport::connection($dsn));
    }

    #[DataProvider('adapters')]
    public function test_atomic_work_recovers_nested_pipeline_failures_and_preserves_earlier_writes(bool $native): void
    {
        $db = $this->connection($native);
        $db->execute('CREATE TEMP TABLE entries (id int PRIMARY KEY)');
        $value = $db->atomic(static function () use ($db): int {
            $db->execute('INSERT INTO entries VALUES (1)');
            try {
                $db->atomic(static function () use ($db): void {
                    $db->execute('INSERT INTO entries VALUES (2)');
                    try {
                        $db->atomic(static fn() => $db->pipeline(static function (Pipeline $pipe): void {
                            $pipe->execute('INSERT INTO entries VALUES (3)');
                            $pipe->execute('INSERT INTO entries VALUES (1)');
                        }));
                        self::fail('The duplicate must fail.');
                    } catch (DatabaseException $failure) {
                        self::assertSame('23505', $failure->sqlState);
                    }
                    self::assertSame([[1], [2]], $db->query('SELECT id FROM entries ORDER BY id')->fetchAllNumeric());
                    throw new RuntimeException('abandon middle scope');
                });
            } catch (RuntimeException $failure) {
                self::assertSame('abandon middle scope', $failure->getMessage());
            }

            return $db->execute('INSERT INTO entries VALUES (4)');
        });
        self::assertSame(1, $value);
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1], [4]], $db->query('SELECT id FROM entries ORDER BY id')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_scalar_parameters_result_shapes_and_cursor_positions(bool $native): void
    {
        $db = $this->connection($native);
        $name = Sql::identifier('a."b');
        $db->execute("CREATE TEMP TABLE {$name} (id int, value text)");
        self::assertSame(2, $db->execute("INSERT INTO {$name} VALUES (?, ?), (?, ?)", [1, null, 2, 'two']));
        $rows = $db->query("SELECT * FROM {$name} ORDER BY id");
        self::assertSame(['id' => 1, 'value' => null], $rows->fetchAssociative());
        self::assertSame([[2, 'two']], $rows->fetchAllNumeric());
        self::assertFalse($rows->fetchOne());
        self::assertFalse($rows->fetchAssociative());
        self::assertSame(
            [['flag' => false, 'number' => (string) (1 / 3)]],
            $db->query('SELECT ?::bool AS flag, ?::text AS number', [false, 1 / 3])->fetchAllAssociative(),
        );
    }

    #[DataProvider('adapters')]
    public function test_await_and_scope_exit_run_abandoned_callbacks_and_keep_results(bool $native): void
    {
        $db = $this->connection($native);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $tx = $db->transactions();
        $order = [];
        $tx->beginTransaction();
        $last = $db->pipeline(static function (Pipeline $pipe) use (&$order): Future {
            $pipe->execute('INSERT INTO pending VALUES (?)', [42])->then(static function (int $affected) use (
                &$order,
            ): void {
                $order[] = $affected;
            });
            $read = $pipe
                ->query('TABLE pending')
                ->then(static fn(Result $rows): int => $rows->fetchOne())
                ->then(static fn(int $id): int => $id + 1);
            self::assertSame(43, $read->await());
            self::assertSame(43, $read->await());
            self::assertSame([1], $order);
            $last = $pipe->execute('UPDATE pending SET id = ?', [3]);
            $last->then(static function (int $affected) use (&$order): void {
                $order[] = $affected;
            });

            return $last;
        });
        self::assertSame([1, 1], $order);
        self::assertTrue($tx->isTransactionActive());
        self::assertSame(3, $db->query('TABLE pending')->fetchOne());
        $tx->rollBack();
        self::assertSame(1, $last->await());
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_a_caught_validation_failure_cannot_escape_the_scope_or_commit(bool $native): void
    {
        $db = $this->connection($native);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('check failed');
        try {
            $db->transactions()->transactional(static function () use ($db, $failure): void {
                $db->pipeline(static function (Pipeline $pipe) use ($failure): void {
                    try {
                        $pipe->execute('INSERT INTO pending VALUES (1)')->then(static fn() => throw $failure);
                        $pipe->synchronize();
                    } catch (RuntimeException $error) {
                        self::assertSame($failure, $error);
                    }
                });
            });
            self::fail('The failed validation must escape the scope.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_sql_failures_identify_the_command_and_leave_recovery_to_the_owner(bool $native): void
    {
        $db = $this->connection($native);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $sql = 'INSERT INTO pending VALUES (?)';
        $db->transactions()->beginTransaction();
        try {
            $db->pipeline(static function (Pipeline $pipe) use ($sql): void {
                $pipe->execute('INSERT INTO pending VALUES (1)');
                $pipe->execute($sql, [1]);
            });
            self::fail('Expected unique violation.');
        } catch (DatabaseException $error) {
            self::assertSame('23505', $error->sqlState);
            self::assertSame($sql, $error->sql);
            self::assertSame([1], $error->params);
            self::assertTrue($db->transactions()->isTransactionActive());
        } finally {
            $db->transactions()->rollBack();
        }
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_a_failed_join_marks_the_transaction_rollback_only(bool $native): void
    {
        $db = $this->connection($native);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $tx = $db->transactions();
        $tx->beginTransaction();
        $db->execute('INSERT INTO pending VALUES (1)');
        try {
            $tx->transactional(static fn() => throw new RuntimeException('joined'), TransactionMode::JoinOrStart);
        } catch (RuntimeException $error) {
            self::assertSame('joined', $error->getMessage());
        }
        try {
            $tx->commit();
        } catch (\Exception) {
            if ($tx->isTransactionActive()) {
                $tx->rollBack();
            }
        }
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_pipelines_require_an_existing_transaction(bool $native): void
    {
        $this->expectException(LogicException::class);
        $this->connection($native)->pipeline(static fn() => null);
    }

    #[DataProvider('adapters')]
    public function test_scopes_are_exclusive_and_expire_on_exit(bool $native): void
    {
        $db = $this->connection($native);
        $db->transactions()->beginTransaction();
        $expired = $db->pipeline(static function (Pipeline $pipe) use ($db): Pipeline {
            try {
                $db->pipeline(static fn() => null);
                self::fail('Nested scope accepted.');
            } catch (LogicException $error) {
                self::assertNotSame('', $error->getMessage());
            }

            return $pipe;
        });
        $db->transactions()->rollBack();
        $this->expectException(LogicException::class);
        $expired->execute('SELECT 1');
    }
}
