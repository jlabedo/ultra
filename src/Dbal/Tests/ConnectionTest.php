<?php

declare(strict_types=1);

namespace Ultra\Dbal\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ultra\Dbal\CheckViolation;
use Ultra\Dbal\Connection;
use Ultra\Dbal\ConnectionDecorator;
use Ultra\Dbal\ConstraintViolation;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\DeadlockDetected;
use Ultra\Dbal\ExclusionViolation;
use Ultra\Dbal\ForeignKeyViolation;
use Ultra\Dbal\Future;
use Ultra\Dbal\LockNotAvailable;
use Ultra\Dbal\NotNullViolation;
use Ultra\Dbal\Pipeline;
use Ultra\Dbal\PipelineDecorator;
use Ultra\Dbal\Result;
use Ultra\Dbal\SerializationFailure;
use Ultra\Dbal\Sql;
use Ultra\Dbal\UniqueConstraintViolation;
use Ultra\Dbal_Doctrine\Connection as Doctrine;
use Ultra\Dbal_Postgres\Connection as Native;
use Ultra\Postgres\Connection as Client;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres_DBAL\Driver;
use Ultra\Postgres_DBAL\Pipeline as DoctrinePipeline;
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
        yield 'native on Doctrine' => ['borrowed'];
        if (extension_loaded('pgsql')) {
            yield 'Doctrine ext-pgsql' => ['pgsql'];
        }
    }

    private function dsn(): string
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise the DBAL adapters.');
        }

        return $dsn;
    }

    private function connection(string $adapter): Connection
    {
        $dsn = $this->dsn();
        if ('native' === $adapter) {
            return new Native(new Client($dsn));
        }

        if ('borrowed' === $adapter) {
            $dsn = (string) preg_replace('/^[^:]+:/', 'ultra-pgsql:', $dsn);

            return new DoctrinePipeline(PostgresConnectionSupport::connection($dsn))->connection();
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
    public function test_returning_queries_distinguish_constraint_violations(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute(<<<'SQL'
            CREATE TEMP TABLE bookings (
                id int PRIMARY KEY,
                parent int REFERENCES bookings,
                slot int4range NOT NULL,
                CHECK (id > 0),
                EXCLUDE USING gist (slot WITH &&)
            )
            SQL);
        $db->execute("INSERT INTO bookings VALUES (1, NULL, '[1,3)')");
        $sql = 'INSERT INTO bookings VALUES (?, ?, ?) RETURNING id';
        foreach ([
            [[2, null, null], '23502', NotNullViolation::class],
            [[2, 9, '[3,5)'], '23503', ForeignKeyViolation::class],
            [[0, null, '[3,5)'], '23514', CheckViolation::class],
            [[2, null, '[2,5)'], '23P01', ExclusionViolation::class],
        ] as [$params, $state, $type]) {
            try {
                $db->query($sql, $params);
                self::fail("Expected $type.");
            } catch (ConstraintViolation $error) {
                self::assertInstanceOf($type, $error);
                self::assertSame($state, $error->sqlState);
                self::assertSame($sql, $error->sql);
                self::assertSame($params, $error->params);
            }
        }
    }

    #[DataProvider('adapters')]
    public function test_execution_classifies_server_errors_by_sqlstate_alone(string $adapter): void
    {
        $db = $this->connection($adapter);
        foreach ([
            ['40001', SerializationFailure::class],
            ['40P01', DeadlockDetected::class],
            ['55P03', LockNotAvailable::class],
            ['P0001', DatabaseException::class],
        ] as [$state, $type]) {
            try {
                $db->execute("DO $$ BEGIN RAISE EXCEPTION 'failure' USING ERRCODE = '$state'; END $$");
                self::fail("Expected $type.");
            } catch (DatabaseException $error) {
                self::assertSame($type, $error::class);
                self::assertSame($state, $error->sqlState);
                self::assertNull($error->constraintName);
                self::assertSame($error->getPrevious()->getMessage(), $error->getMessage());
            }
        }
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
        } catch (UniqueConstraintViolation $error) {
            self::assertInstanceOf(ConstraintViolation::class, $error);
            self::assertSame('23505', $error->sqlState);
            self::assertInstanceOf(
                in_array($adapter, ['native', 'borrowed'], true) ? PostgresException::class : DriverException::class,
                $error->getPrevious(),
            );
            $ultra =
                in_array($adapter, ['native', 'borrowed'], true)
                || 'doctrine' === $adapter && str_starts_with($this->dsn(), 'ultra-pgsql:');
            self::assertSame($ultra ? 'pending_pkey' : null, $error->constraintName);
            self::assertSame($sql, $error->sql);
            self::assertSame([1], $error->params);
            self::assertTrue($db->transactions()->isTransactionActive());
        } finally {
            $db->transactions()->rollBack();
        }
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_deferred_constraints_fail_at_commit_and_leave_the_session_reusable(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        $tx = $db->transactions();
        $write = static function () use ($db): void {
            self::assertSame(2, $db->execute('INSERT INTO pending VALUES (1), (1)'));
        };
        foreach ([
            static fn() => $db->atomic($write),
            static fn() => $tx->transactional($write),
            static function () use ($tx, $write): void {
                $tx->beginTransaction();
                $write();
                $tx->commit();
            },
        ] as $run) {
            try {
                $run();
                self::fail('Commit must check the deferred constraint.');
            } catch (UniqueConstraintViolation $error) {
                self::assertSame('23505', $error->sqlState);
                self::assertNull($error->sql);
                self::assertSame([], $error->params);
                self::assertInstanceOf(
                    'native' === $adapter ? PostgresException::class : DriverException::class,
                    $error->getPrevious(),
                );
                if (in_array($adapter, ['native', 'borrowed'], true)) {
                    self::assertSame('pending_id_key', $error->constraintName);
                }
            }
            self::assertFalse($tx->isTransactionActive());
            self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
        }
    }

    #[DataProvider('adapters')]
    public function test_failed_savepoint_creation_preserves_the_outer_transaction_for_rollback(string $adapter): void
    {
        $db = $this->connection($adapter);
        $tx = $db->transactions();
        $tx->beginTransaction();
        try {
            try {
                $db->execute('SELECT 1 / 0');
                self::fail('Expected division by zero.');
            } catch (DatabaseException $error) {
                self::assertSame('22012', $error->sqlState);
            }
            $db->atomic(static fn() => self::fail('An aborted transaction cannot create a savepoint.'));
            self::fail('Expected a savepoint error.');
        } catch (DatabaseException $error) {
            self::assertSame('25P02', $error->sqlState);
            self::assertTrue($tx->isTransactionActive());
        } finally {
            $tx->rollBack();
        }
        self::assertFalse($tx->isTransactionActive());
        self::assertSame(1, $db->query('SELECT 1')->fetchOne());
    }

    public function test_lazy_doctrine_session_failures_are_reported_by_the_api_in_use(): void
    {
        $doctrine = DriverManager::getConnection(['driverClass' => Driver::class, 'host' => '/dev/null']);
        $pipeline = new DoctrinePipeline($doctrine);
        foreach ([new Doctrine($doctrine), $pipeline->connection()] as $db) {
            foreach ([static fn() => $db->query('SELECT 1'), $db->transactions()->beginTransaction(...)] as $command) {
                try {
                    $command();
                    self::fail('The PostgreSQL socket must be unavailable.');
                } catch (DatabaseException $error) {
                    self::assertSame('08001', $error->sqlState);
                    self::assertInstanceOf(DriverException::class, $error->getPrevious());
                }
            }
        }
        $this->expectException(DriverException::class);
        $pipeline->client();
    }

    public function test_begin_on_a_closed_native_connection_retains_the_transport_failure(): void
    {
        $client = new Client($this->dsn());
        $db = new Native($client);
        $client->close();
        try {
            $db->transactions()->beginTransaction();
            self::fail('The session is closed.');
        } catch (DatabaseException $error) {
            self::assertSame('08003', $error->sqlState);
            self::assertInstanceOf(PostgresException::class, $error->getPrevious());
            self::assertFalse($db->transactions()->isTransactionActive());
        }
    }

    public function test_atomic_work_preserves_exceptions_from_direct_doctrine_calls(): void
    {
        $doctrine = PostgresConnectionSupport::connection($this->dsn());
        $db = new Doctrine($doctrine);
        $work = static fn() => $doctrine->executeStatement('SELECT 1 / 0');
        foreach ([$work, static fn() => $db->atomic($work)] as $callback) {
            try {
                $db->atomic($callback);
                self::fail('Expected a Doctrine error.');
            } catch (DriverException $error) {
                self::assertSame('22012', $error->getSQLState());
            }
            self::assertFalse($doctrine->isTransactionActive());
        }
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
            self::fail('A rollback-only transaction must reject commit.');
        } catch (LogicException) {
            self::assertTrue($tx->isTransactionActive());
            $tx->rollBack();
        }
        self::assertSame([], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_transaction_controls_require_an_active_transaction(string $adapter): void
    {
        $tx = $this->connection($adapter)->transactions();
        foreach ([$tx->commit(...), $tx->rollBack(...), $tx->setRollbackOnly(...)] as $control) {
            try {
                $control();
                self::fail('The transaction is idle.');
            } catch (LogicException) {
                self::assertFalse($tx->isTransactionActive());
            }
        }
    }

    #[DataProvider('adapters')]
    public function test_autocommit_reads_share_a_session_and_outlive_the_pipeline(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE documents (id int, title text)');
        $db->execute("INSERT INTO documents VALUES (1, 'a'), (2, 'b')");
        $latest = $db->pipeline(static function (Pipeline $pipe): Future {
            $count = $pipe->query('SELECT count(*) FROM documents');
            $latest = $pipe->query('SELECT title FROM documents ORDER BY id DESC LIMIT 1');
            self::assertSame(2, $count->await()->fetchOne());

            return $latest->then(static fn(Result $rows) => $rows->fetchOne());
        });
        self::assertSame('b', $latest->await());
        self::assertFalse($db->transactions()->isTransactionActive());
    }

    #[DataProvider('adapters')]
    public function test_autocommit_reports_a_later_validation_on_first_await_without_undoing_writes(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('missed row');
        $observed = null;
        try {
            $db->pipeline(static function (Pipeline $pipe) use ($db, $failure, &$observed): void {
                self::assertFalse($db->transactions()->isTransactionActive());
                $first = $pipe->query('SELECT 1');
                $pipe->execute('INSERT INTO pending VALUES (1)');
                $pipe->execute('UPDATE pending SET id = 2 WHERE id = 0')->then(static function (int $count) use (
                    $failure,
                ): void {
                    if (0 === $count) {
                        throw $failure;
                    }
                });
                try {
                    $first->await();
                } catch (RuntimeException $error) {
                    $observed = $error;
                }
            });
            self::fail('A caught validation failure must still fail the scope.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame($failure, $observed);
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1]], $db->query('TABLE pending')->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_autocommit_keeps_synchronized_writes_when_the_next_group_fails(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $saved = null;
        $skipped = null;
        $observed = null;
        try {
            $db->pipeline(static function (Pipeline $pipe) use (&$saved, &$skipped, &$observed): void {
                $saved = $pipe->execute('INSERT INTO pending VALUES (1)');
                self::assertSame(1, $saved->await());
                $read = $pipe->query('TABLE pending');
                $pipe->execute('INSERT INTO pending VALUES (1)');
                $skipped = $pipe->execute('INSERT INTO pending VALUES (2)')->then(
                    static fn() => self::fail('Skipped command'),
                );
                try {
                    $read->await();
                } catch (UniqueConstraintViolation $error) {
                    $observed = $error;
                }
            });
            self::fail('The failed group must fail the scope.');
        } catch (UniqueConstraintViolation $error) {
            self::assertSame($error, $observed);
        }
        self::assertSame(1, $saved->await());
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1]], $db->query('TABLE pending')->fetchAllNumeric());
        $this->expectExceptionObject($observed);
        $skipped->await();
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
