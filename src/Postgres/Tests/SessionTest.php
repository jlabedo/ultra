<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Ultra\Postgres\CheckViolation;
use Ultra\Postgres\Connection as Native;
use Ultra\Postgres\ConstraintViolation;
use Ultra\Postgres\DeadlockDetected;
use Ultra\Postgres\ExclusionViolation;
use Ultra\Postgres\ForeignKeyViolation;
use Ultra\Postgres\Future;
use Ultra\Postgres\LockNotAvailable;
use Ultra\Postgres\NotNullViolation;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Rows;
use Ultra\Postgres\SerializationFailure;
use Ultra\Postgres\Session;
use Ultra\Postgres\SessionDecorator;
use Ultra\Postgres\Sql;
use Ultra\Postgres\UniqueConstraintViolation;
use Ultra\Postgres_Doctrine\Connection as Doctrine;
use Ultra\Postgres_Doctrine\Driver;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Transaction\TransactionMode;

/** Shared scenarios run against both adapters on independent PostgreSQL sessions. */
final class SessionTest extends TestCase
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
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise PostgreSQL sessions.');
        }

        return $dsn;
    }

    private function connection(string $adapter): Session
    {
        $dsn = $this->dsn();
        if ('native' === $adapter) {
            return new Native($dsn);
        }

        if ('borrowed' === $adapter) {
            $dsn = (string) preg_replace('/^[^:]+:/', 'ultra-pgsql:', $dsn);

            return new Doctrine(PostgresConnectionSupport::connection($dsn), pipelineSize: 64);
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
        $db = new class($inner) extends SessionDecorator {
            public string $source = 'immediate';

            public function query(string $sql, array $params = []): Future
            {
                $this->inner->query("SELECT set_config('ultra.source', ?, true)", [$this->source]);
                return parent::query($sql, $params);
            }
        };
        self::assertSame($inner->transactions(), $db->transactions());
        $last = $db->atomic(static function () use ($db): Future {
            $db->execute('CREATE TEMP TABLE log (source text) ON COMMIT DROP');
            self::assertSame(
                'immediate',
                $db->query('SELECT current_setting(?)', ['ultra.source'])->await()->fetchOne(),
            );

            $insert = "INSERT INTO log VALUES (current_setting('ultra.source'))";
            $db->execute($insert);
            $db->source = 'pipeline';
            $read = $db->query('SELECT current_setting(?)', ['ultra.source']);
            $db->execute($insert);
            $db->synchronize();
            self::assertSame('pipeline', $read->await()->fetchOne());

            return $db->query('SELECT source FROM log ORDER BY source');
        });
        self::assertSame([['immediate'], ['pipeline']], $last->await()->fetchAllNumeric());
    }

    public function test_constructing_the_doctrine_adapter_and_obtaining_the_manager_are_lazy(): void
    {
        $postgres = DriverManager::getConnection(['driver' => 'pdo_pgsql']);
        $db = new Doctrine($postgres);
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertFalse($postgres->isConnected());
    }

    public function test_doctrine_binds_scalar_values_and_preserves_its_transaction_nesting(): void
    {
        $doctrine = PostgresConnectionSupport::connection($this->dsn());
        $db = new Doctrine($doctrine);
        $tx = $db->transactions();
        $db->execute('CREATE TEMP TABLE entries (id INTEGER PRIMARY KEY, enabled BOOLEAN, label TEXT)');
        $insert = 'INSERT INTO entries VALUES (?, ?, ?)';
        $db->execute($insert, [1, false, null]);
        $tx->transactional(static function () use ($db, $insert, $doctrine): void {
            try {
                $db->atomic(static function () use ($db, $insert): void {
                    $db->execute($insert, [2, true, 'discarded']);
                    $db->execute($insert, [1, true, 'duplicate']);
                });
                self::fail('The primary key must reject the duplicate.');
            } catch (PostgresException $failure) {
                self::assertSame($insert, $failure->sql);
                self::assertSame([1, true, 'duplicate'], $failure->params);
                self::assertInstanceOf(DriverException::class, $failure->getPrevious());
            }
            self::assertSame(1, $doctrine->getTransactionNestingLevel());
            self::assertSame(1, $db->execute($insert, [3, true, 'saved'])->await());
        });
        $result = $db->query('SELECT id, enabled::int, label FROM entries ORDER BY id')->then(
            static fn(Rows $rows): array => $rows->fetchAllNumeric(),
        );
        self::assertSame([[1, 0, null], [3, 1, 'saved']], $result->await());
        self::assertFalse($tx->isTransactionActive());
        self::assertSame(
            [42, 0, 1],
            $db
                ->query('SELECT ?::int, ?::boolean::int, ?::boolean::int', [42, false, true])
                ->await()
                ->fetchAllNumeric()[0],
        );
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
                        $db->atomic(static function () use ($db): void {
                            $db->execute('INSERT INTO entries VALUES (3)');
                            $db->execute('INSERT INTO entries VALUES (1)');
                        });
                        self::fail('The duplicate must fail.');
                    } catch (PostgresException $failure) {
                        self::assertSame('23505', $failure->sqlState);
                    }
                    self::assertSame(
                        [[1], [2]],
                        $db->query('SELECT id FROM entries ORDER BY id')->await()->fetchAllNumeric(),
                    );
                    throw new RuntimeException('abandon middle scope');
                });
            } catch (RuntimeException $failure) {
                self::assertSame('abandon middle scope', $failure->getMessage());
            }

            return $db->execute('INSERT INTO entries VALUES (4)')->await();
        });
        self::assertSame(1, $value);
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1], [4]], $db->query('SELECT id FROM entries ORDER BY id')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_scalar_parameters_result_shapes_and_cursor_positions(string $adapter): void
    {
        $db = $this->connection($adapter);
        $name = Sql::identifier('a."b');
        $db->execute("CREATE TEMP TABLE {$name} (id int, value text)");
        self::assertSame(2, $db->execute("INSERT INTO {$name} VALUES (?, ?), (?, ?)", [1, null, 2, 'two'])->await());
        $rows = $db->query("SELECT * FROM {$name} ORDER BY id")->await();
        self::assertSame(['id' => 1, 'value' => null], $rows->fetchAssociative());
        self::assertSame([[2, 'two']], $rows->fetchAllNumeric());
        self::assertFalse($rows->fetchOne());
        self::assertFalse($rows->fetchAssociative());
        self::assertSame(
            [['flag' => false, 'number' => (string) (1 / 3)]],
            $db
                ->query('SELECT ?::bool AS flag, ?::text AS number', [false, 1 / 3])
                ->await()
                ->fetchAllAssociative(),
        );
    }

    #[DataProvider('adapters')]
    public function test_bulk_reads_consume_only_the_remaining_rows_once(string $adapter): void
    {
        $db = $this->connection($adapter);
        $sql = 'SELECT value FROM (VALUES (NULL::int), (42)) AS results(value) ORDER BY value NULLS FIRST';
        $rows = $db->query($sql)->await();
        self::assertNull($rows->fetchOne());
        self::assertSame([['value' => 42]], $rows->fetchAllAssociative());
        self::assertSame([], $rows->fetchAllNumeric());

        $rows = $db->query($sql)->await();
        self::assertSame([[null], [42]], $rows->fetchAllNumeric());
        self::assertFalse($rows->fetchOne());
        self::assertSame([], $rows->fetchAllAssociative());

        $rows = $db->query($sql)->await();
        self::assertSame([['value' => null], ['value' => 42]], $rows->fetchAllAssociative());
        self::assertFalse($rows->fetchAssociative());
        self::assertSame([], $rows->fetchAllAssociative());
    }

    #[DataProvider('adapters')]
    public function test_await_and_synchronization_run_abandoned_callbacks_and_keep_results(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $tx = $db->transactions();
        $order = [];
        $tx->beginTransaction();
        $db->execute('INSERT INTO pending VALUES (?)', [42])->then(static function (int $affected) use (&$order): void {
            $order[] = $affected;
        });
        $read = $db
            ->query('TABLE pending')
            ->then(static fn(Rows $rows): int => $rows->fetchOne())
            ->then(static fn(int $id): int => $id + 1);
        self::assertSame(43, $read->await());
        self::assertSame(43, $read->await());
        self::assertSame([1], $order);
        $last = $db->execute('UPDATE pending SET id = ?', [3]);
        $last->then(static function (int $affected) use (&$order): void {
            $order[] = $affected;
        });

        $db->synchronize();
        self::assertSame([1, 1], $order);
        self::assertTrue($tx->isTransactionActive());
        self::assertSame(3, $db->query('TABLE pending')->await()->fetchOne());
        $tx->rollBack();
        self::assertSame(1, $last->await());
        self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_a_caught_validation_failure_prevents_commit(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('check failed');
        try {
            $db->transactions()->transactional(static function () use ($db, $failure): void {
                self::assertNull($db->pipelineError);
                try {
                    $db->execute('INSERT INTO pending VALUES (1)')->then(static fn() => throw $failure);
                    $db->synchronize();
                } catch (RuntimeException $error) {
                    self::assertSame($failure, $error);
                    self::assertSame($failure, $db->pipelineError);
                }
            });
            self::fail('The failed validation must prevent commit.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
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
                $db->query($sql, $params)->await();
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
            ['P0001', PostgresException::class],
        ] as [$state, $type]) {
            try {
                $db->execute("DO $$ BEGIN RAISE EXCEPTION 'failure' USING ERRCODE = '$state'; END $$")->await();
                self::fail("Expected $type.");
            } catch (PostgresException $error) {
                self::assertSame($type, $error::class);
                self::assertSame($state, $error->sqlState);
                self::assertNull($error->constraintName);
                if (in_array($adapter, ['native', 'borrowed'], true)) {
                    self::assertSame('failure', $error->fields['M']);
                    self::assertNull($error->getPrevious());
                } else {
                    self::assertSame($error->getPrevious()->getMessage(), $error->getMessage());
                }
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
            $db->execute('INSERT INTO pending VALUES (1)');
            $db->execute($sql, [1])->await();
            self::fail('Expected unique violation.');
        } catch (UniqueConstraintViolation $error) {
            self::assertInstanceOf(ConstraintViolation::class, $error);
            self::assertSame('23505', $error->sqlState);
            if (in_array($adapter, ['native', 'borrowed'], true)) {
                self::assertNull($error->getPrevious());
            } else {
                self::assertInstanceOf(DriverException::class, $error->getPrevious());
            }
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
        self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_deferred_constraints_fail_at_commit_and_leave_the_session_reusable(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        $tx = $db->transactions();
        $write = static function () use ($db): void {
            self::assertSame(2, $db->execute('INSERT INTO pending VALUES (1), (1)')->await());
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
                if ('native' === $adapter) {
                    self::assertNull($error->getPrevious());
                } else {
                    self::assertInstanceOf(DriverException::class, $error->getPrevious());
                }
                if (in_array($adapter, ['native', 'borrowed'], true)) {
                    self::assertSame('pending_id_key', $error->constraintName);
                }
            }
            self::assertFalse($tx->isTransactionActive());
            self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
        }
    }

    #[DataProvider('adapters')]
    public function test_a_failed_group_prevents_savepoint_creation_until_rollback(string $adapter): void
    {
        $db = $this->connection($adapter);
        $tx = $db->transactions();
        $tx->beginTransaction();
        try {
            try {
                $db->execute('SELECT 1 / 0')->await();
                self::fail('Expected division by zero.');
            } catch (PostgresException $error) {
                self::assertSame('22012', $error->sqlState);
            }
            $db->atomic(static fn() => self::fail('An aborted transaction cannot create a savepoint.'));
            self::fail('Expected a savepoint error.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
            self::assertTrue($tx->isTransactionActive());
        } finally {
            $tx->rollBack();
        }
        self::assertFalse($tx->isTransactionActive());
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchOne());
    }

    public function test_an_external_sql_error_leaves_savepoint_recovery_to_the_transaction_owner(): void
    {
        $dsn = (string) preg_replace('/^[^:]+:/', 'ultra-pgsql:', $this->dsn());
        $session = PostgresConnectionSupport::connection($dsn);
        foreach ([new Doctrine($session), new Doctrine($session, pipelineSize: 64)] as $db) {
            $tx = $db->transactions();
            $tx->beginTransaction();
            try {
                try {
                    $session->executeStatement('SELECT 1 / 0');
                    self::fail('Expected division by zero.');
                } catch (DriverException $error) {
                    self::assertSame('22012', $error->getSQLState());
                }
                $db->atomic(static fn() => self::fail('An aborted transaction cannot create a savepoint.'));
                self::fail('Expected a savepoint error.');
            } catch (PostgresException $error) {
                self::assertSame('25P02', $error->sqlState);
                self::assertTrue($tx->isTransactionActive());
            } finally {
                $tx->rollBack();
            }
            self::assertSame(1, $db->query('SELECT 1')->await()->fetchOne());
        }
    }

    public function test_lazy_doctrine_session_failures_are_reported_by_the_api_in_use(): void
    {
        $doctrine = DriverManager::getConnection(['driverClass' => Driver::class, 'host' => '/dev/null']);
        foreach ([new Doctrine($doctrine), new Doctrine($doctrine, pipelineSize: 64)] as $db) {
            foreach ([
                static fn() => $db->query('SELECT 1')->await(),
                $db->transactions()->beginTransaction(...),
            ] as $command) {
                try {
                    $command();
                    self::fail('The PostgreSQL socket must be unavailable.');
                } catch (PostgresException $error) {
                    self::assertSame('08001', $error->sqlState);
                    self::assertInstanceOf(DriverException::class, $error->getPrevious());
                }
            }
        }
        $this->expectException(DriverException::class);
        $doctrine->getNativeConnection();
    }

    public function test_begin_on_a_closed_native_connection_retains_the_transport_failure(): void
    {
        $db = new Native($this->dsn());
        $db->close();
        try {
            $db->transactions()->beginTransaction();
            self::fail('The session is closed.');
        } catch (PostgresException $error) {
            self::assertSame('08003', $error->sqlState);
            self::assertNull($error->getPrevious());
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
        self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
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
    public function test_autocommit_reads_share_a_session_and_map_results(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE documents (id int, title text)');
        $db->execute("INSERT INTO documents VALUES (1, 'a'), (2, 'b')");
        $count = $db->query('SELECT count(*) FROM documents');
        $latest = $db->query('SELECT title FROM documents ORDER BY id DESC LIMIT 1');
        self::assertSame(2, $count->await()->fetchOne());

        $latest = $latest->then(static fn(Rows $rows) => $rows->fetchOne());
        self::assertSame('b', $latest->await());
        self::assertFalse($db->transactions()->isTransactionActive());
    }

    #[DataProvider('adapters')]
    public function test_repositories_share_pending_commands_on_the_same_connection(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $insert = static fn(int $id): Future => $db->execute('INSERT INTO pending VALUES (?)', [$id]);
        $read = static fn(): Future => $db->query('SELECT sum(id) FROM pending')->then(
            static fn(Rows $rows): int => $rows->fetchOne(),
        );
        $first = $insert(1);
        $value = $read();
        $insert(2);
        $sum = $read();
        $insert(3);
        self::assertSame(3, $sum->await());
        $last = $read();
        self::assertSame(1, $first->await());
        self::assertSame(1, $value->await());
        self::assertSame(6, $last->await());
        self::assertSame(6, $read()->await());
    }

    #[DataProvider('adapters')]
    public function test_only_abandoned_work_warns_when_the_connection_is_released(string $adapter): void
    {
        $db = $this->connection($adapter);
        $abandoned = $this->connection($adapter);
        $missed = $this->connection($adapter);
        gc_collect_cycles();
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];
            return true;
        }, E_USER_WARNING);
        try {
            $values = [];
            $db->query('SELECT 1')->then(static function (Rows $result) use (&$values): void {
                $values[] = $result->fetchOne();
            });
            $db->synchronize();
            $late = $db->query('SELECT 2');
            unset($db);
            self::assertSame(2, $late->await()->fetchOne());
            gc_collect_cycles();
            self::assertSame([], $warnings);
            self::assertSame([1], $values);

            $abandoned->query('SELECT 3')->then(static fn() => self::fail('Destruction must not run callbacks.'));
            unset($abandoned);
            gc_collect_cycles();
            self::assertCount(1, $warnings);
            self::assertSame(E_USER_WARNING, $warnings[0][0]);
            self::assertStringContainsString('synchronize()', $warnings[0][1]);

            $missed->query('SELECT 1 / 0');
            self::assertSame(4, $missed->query('SELECT 4')->await()->fetchOne());
            unset($missed);
            gc_collect_cycles();
            self::assertCount(2, $warnings);
        } finally {
            restore_error_handler();
        }
    }

    #[DataProvider('adapters')]
    public function test_autocommit_reports_an_awaited_validation_once(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('missed row');
        $first = $db->query('SELECT 1');
        $db->execute('INSERT INTO pending VALUES (1)');
        $check = $db->execute('UPDATE pending SET id = 2 WHERE id = 0')->then(static function (int $count) use (
            $failure,
        ): void {
            if (0 === $count) {
                throw $failure;
            }
        });
        self::assertSame(1, $first->await()->fetchOne());
        try {
            $check->await();
            self::fail('The failed validation must reject its future.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        $db->synchronize();
        self::assertNull($db->pipelineError);
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1]], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_autocommit_drains_independent_commands_after_an_error_and_keeps_their_results(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $saved = $db->execute('INSERT INTO pending VALUES (1)');
        $read = $db->query('TABLE pending');
        $duplicate = $db->execute('INSERT INTO pending VALUES (1)')->then(static fn() => self::fail('Failed command'));
        $last = $db->execute('INSERT INTO pending VALUES (2)');
        $id = $read->then(static fn(Rows $rows): int => $rows->fetchOne());
        self::assertSame(1, $id->await());
        self::assertNull($db->pipelineError);
        try {
            $db->synchronize();
            self::fail('Synchronization must surface an unobserved failure.');
        } catch (UniqueConstraintViolation $observed) {
            try {
                $duplicate->await();
                self::fail('The failed future keeps its error after synchronization.');
            } catch (UniqueConstraintViolation $error) {
                self::assertSame($observed, $error);
            }
        }
        self::assertSame(1, $saved->await());
        self::assertSame(1, $last->await());
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([[1], [2]], $db->query('TABLE pending ORDER BY id')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_awaiting_past_a_failure_leaves_unobserved_errors_for_synchronization(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $first = $db->query('SELECT 1 / 0');
        $invalid = $db->query("SELECT 'invalid'::int");
        $last = $db->query('SELECT 42');
        self::assertSame(42, $last->await()->fetchOne());
        try {
            $invalid->await();
            self::fail('The second future must report its own error.');
        } catch (PostgresException $error) {
            self::assertSame('22P02', $error->sqlState);
        }
        try {
            $db->synchronize();
            self::fail('The first failure must remain observable.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
            try {
                $first->await();
                self::fail('The first future retains its own error.');
            } catch (PostgresException $again) {
                self::assertSame($error, $again);
            }
        }
        $db->synchronize();
        self::assertSame([], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_futures_keep_their_outcome_across_transactions(string $adapter): void
    {
        $db = $this->connection($adapter);
        $tx = $db->transactions();
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $db->execute('INSERT INTO pending VALUES (1)');
        $tx->beginTransaction();
        self::assertTrue($tx->isTransactionActive());
        $discarded = $db->execute('INSERT INTO pending VALUES (2)');
        $tx->rollBack();
        self::assertFalse($tx->isTransactionActive());
        self::assertSame(1, $discarded->await());
        $failure = new RuntimeException('late validation');
        try {
            $discarded->then(static fn() => throw $failure);
            self::fail('A settled future must run its callback immediately.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertNull($db->pipelineError);
        }

        $saved = $tx->transactional(static fn() => $db->execute('INSERT INTO pending VALUES (3)'));
        self::assertSame(1, $saved->await());
        self::assertFalse($tx->isTransactionActive());
        $db->execute('INSERT INTO pending VALUES (4)');
        $last = $db->query('TABLE pending ORDER BY id');
        self::assertSame([[1], [3], [4]], $last->await()->fetchAllNumeric());
        $this->expectException(PostgresException::class);
        $db->query('SELECT 1 / 0')->await();
    }

    #[DataProvider('adapters')]
    public function test_commit_checks_ignored_validations_and_rollback_allows_more_work(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int)');
        $failure = new RuntimeException('missed row');
        $tx = $db->transactions();
        try {
            $tx->transactional(static function () use ($db, $failure): void {
                $db->execute('INSERT INTO pending VALUES (1)')->then(static fn() => throw $failure);
            });
            self::fail('A failed validation must prevent commit.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertFalse($tx->isTransactionActive());
        self::assertNull($db->pipelineError);
        $db->atomic(static fn() => $db->execute('INSERT INTO pending VALUES (2)'));
        self::assertSame([[2]], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_validation_cannot_reenter_transaction_control(string $adapter): void
    {
        $db = $this->connection($adapter);
        $tx = $db->transactions();
        $tx->transactional(static function () use ($db, $tx): void {
            $db->query('SELECT 1')->then(static function () use ($tx): void {
                try {
                    $tx->rollBack();
                    self::fail('A validation cannot roll back its own group.');
                } catch (LogicException) {
                    self::assertTrue($tx->isTransactionActive());
                }
            });
        });
        self::assertFalse($tx->isTransactionActive());
    }

    #[DataProvider('adapters')]
    public function test_atomic_rolls_back_only_the_failed_pipeline_work_to_its_savepoint(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $db->atomic(static function () use ($db): void {
            $db->execute('INSERT INTO pending VALUES (1)');
            try {
                $db->atomic(static function () use ($db): void {
                    $db->execute('INSERT INTO pending VALUES (2)');
                    $db->execute('INSERT INTO pending VALUES (1)');
                });
                self::fail('An ignored duplicate must prevent savepoint release.');
            } catch (UniqueConstraintViolation $error) {
                self::assertSame('23505', $error->sqlState);
            }
            self::assertTrue($db->transactions()->isTransactionActive());
            self::assertNull($db->pipelineError);
            $db->execute('INSERT INTO pending VALUES (3)');
        });
        self::assertSame([[1], [3]], $db->query('TABLE pending ORDER BY id')->await()->fetchAllNumeric());
    }

    #[DataProvider('adapters')]
    public function test_failed_autocommit_work_prevents_begin_even_if_the_future_is_ignored(string $adapter): void
    {
        $db = $this->connection($adapter);
        try {
            $db->query('SELECT 1 / 0')->await();
            $db->transactions()->transactional(static fn() => self::fail('The transaction must not start.'));
            self::fail('The pending error must escape.');
        } catch (PostgresException $failure) {
            self::assertSame('22012', $failure->sqlState);
        }
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchOne());
    }

    #[DataProvider('adapters')]
    public function test_a_failed_commit_restores_autocommit_in_the_same_pipeline(string $adapter): void
    {
        $db = $this->connection($adapter);
        $db->execute('CREATE TEMP TABLE pending (id int UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        try {
            $db->transactions()->transactional(static fn() => $db->execute('INSERT INTO pending VALUES (1), (1)'));
            self::fail('The deferred constraint must fail at commit.');
        } catch (UniqueConstraintViolation $failure) {
            self::assertNull($failure->sql);
        }
        self::assertFalse($db->transactions()->isTransactionActive());
        $db->execute('INSERT INTO pending VALUES (2)');
        self::assertSame([[2]], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }
}
