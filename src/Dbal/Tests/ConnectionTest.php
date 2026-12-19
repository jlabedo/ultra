<?php

declare(strict_types=1);

namespace Ultra\Dbal\Tests;

use Doctrine\DBAL\DriverManager;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ultra\Dbal\Connection;
use Ultra\Dbal\ConnectionDecorator;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Pipeline;
use Ultra\Dbal\PipelineDecorator;
use Ultra\Dbal\Result;
use Ultra\Dbal\Sql;
use Ultra\Dbal_Doctrine\Connection as Doctrine;
use Ultra\Dbal_Postgres\Connection as Native;
use Ultra\Postgres\Connection as Client;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Transaction\TransactionMode;

/** Shared scenarios run against both adapters on independent PostgreSQL sessions. */
final class ConnectionTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function adapters(): iterable
    {
        yield 'Doctrine' => ['doctrine'];
        yield 'native' => ['native'];
        if (extension_loaded('pgsql')) {
            yield 'Doctrine ext-pgsql' => ['pgsql'];
        }
    }

    private function connection(string $adapter): Connection
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise the DBAL adapters.');
        }

        if ('native' === $adapter) {
            return new Native(new Client($dsn));
        }

        $connection = PostgresConnectionSupport::connection($dsn);
        if ('pgsql' === $adapter) {
            $params = $connection->getParams();
            unset($params['driverClass']);
            $params['driver'] = 'pgsql';
            $connection = DriverManager::getConnection($params);
        }

        return new Doctrine($connection);
    }

    #[DataProvider('adapters')]
    public function test_decorators_can_interleave_commands_on_the_same_session(string $adapter): void
    {
        $inner = $this->connection($adapter);
        $db = new class($inner) extends ConnectionDecorator {
            public function query(string $sql, array $params = []): Result
            {
                $this->inner->execute("SET LOCAL ultra.source = 'immediate'");

                return parent::query($sql, $params);
            }

            public function pipeline(callable $work): mixed
            {
                return parent::pipeline(static fn(Pipeline $pipe) => $work(new class($pipe) extends PipelineDecorator {
                    public function query(string $sql, array $params = []): Future
                    {
                        $this->inner->execute("SET LOCAL ultra.source = 'pipeline'");

                        return parent::query($sql, $params);
                    }
                }));
            }
        };
        self::assertSame($inner->transactions(), $db->transactions());
        $last = $db->atomic(static function () use ($db): Future {
            $db->execute('CREATE TEMP TABLE log (source text) ON COMMIT DROP');
            self::assertSame('immediate', $db->query('SELECT current_setting(?)', ['ultra.source'])->fetchOne());

            return $db->pipeline(static function (Pipeline $pipe): Future {
                $insert = "INSERT INTO log VALUES (current_setting('ultra.source'))";
                $pipe->execute($insert);
                $read = $pipe->query('SELECT current_setting(?)', ['ultra.source']);
                $pipe->execute($insert);
                $pipe->synchronize();
                self::assertSame('pipeline', $read->await()->fetchOne());

                return $pipe->query('SELECT source FROM log ORDER BY source');
            });
        });
        self::assertSame([['immediate'], ['pipeline']], $last->await()->fetchAllNumeric());
    }

    public function test_doctrine_defers_platform_validation_and_rejects_non_postgres_sql(): void
    {
        $postgres = DriverManager::getConnection(['driver' => 'pdo_pgsql']);
        new Doctrine($postgres);
        self::assertFalse($postgres->isConnected());

        $sqlite = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db = new Doctrine($sqlite);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ultra DBAL requires PostgreSQL.');
        $db->execute('CREATE TABLE documents (id int)');
    }

    #[DataProvider('adapters')]
    public function test_atomic_work_recovers_nested_pipeline_failures_and_preserves_earlier_writes(string $adapter): void
    {
        $db = $this->connection($adapter);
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
    public function test_scalar_parameters_result_shapes_and_cursor_positions(string $adapter): void
    {
        $db = $this->connection($adapter);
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
    public function test_bulk_reads_consume_only_the_remaining_rows_once(string $adapter): void
    {
        $db = $this->connection($adapter);
        $sql = 'SELECT value FROM (VALUES (NULL::int), (42)) AS results(value) ORDER BY value NULLS FIRST';
        $rows = $db->query($sql);
        self::assertNull($rows->fetchOne());
        self::assertSame([['value' => 42]], $rows->fetchAllAssociative());
        self::assertSame([], $rows->fetchAllNumeric());

        $rows = $db->query($sql);
        self::assertSame([[null], [42]], $rows->fetchAllNumeric());
        self::assertFalse($rows->fetchOne());
        self::assertSame([], $rows->fetchAllAssociative());

        $rows = $db->query($sql);
        self::assertSame([['value' => null], ['value' => 42]], $rows->fetchAllAssociative());
        self::assertFalse($rows->fetchAssociative());
        self::assertSame([], $rows->fetchAllAssociative());
    }

    #[DataProvider('adapters')]
    public function test_await_and_scope_exit_run_abandoned_callbacks_and_keep_results(string $adapter): void
    {
        $db = $this->connection($adapter);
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
    public function test_a_caught_validation_failure_cannot_escape_the_scope_or_commit(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('check failed');
        try {
            $db->transactions()->transactional(static function () use ($db, $failure): void {
                $db->pipeline(static function (Pipeline $inner) use ($failure): void {
                    $pipe = new class($inner) extends PipelineDecorator {};
                    self::assertNull($pipe->error);
                    try {
                        $pipe->execute('INSERT INTO pending VALUES (1)')->then(static fn() => throw $failure);
                        $pipe->synchronize();
                    } catch (RuntimeException $error) {
                        self::assertSame($failure, $error);
                        self::assertSame($failure, $pipe->error);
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
    public function test_sql_failures_identify_the_command_and_leave_recovery_to_the_owner(string $adapter): void
    {
        $db = $this->connection($adapter);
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
    public function test_a_failed_join_marks_the_transaction_rollback_only(string $adapter): void
    {
        $db = $this->connection($adapter);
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
    public function test_pipelines_require_an_existing_transaction(string $adapter): void
    {
        $this->expectException(LogicException::class);
        $this->connection($adapter)->pipeline(static fn() => null);
    }

    #[DataProvider('adapters')]
    public function test_scopes_are_exclusive_and_expire_on_exit(string $adapter): void
    {
        $db = $this->connection($adapter);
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
