<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Result;

final class FutureTest extends PostgresTestCase
{
    public function test_dependent_queries_run_after_driver_validation_and_retain_their_outcome(): void
    {
        $db = new Connection($this->dsn);
        $calls = 0;
        $reads = Futures::all([
            'first' => $db->query('SELECT 1')->then(static fn(Result $row): int => $row->fetchOne()),
            'second' => Futures::value(2),
        ]);
        $sum = Futures::after($reads, static function (array $values) use ($db, &$calls): int {
            ++$calls;
            return $db->query('SELECT ?::int + ?::int', [$values['first'], $values['second']])->await()->fetchOne();
        });
        self::assertSame(0, $calls);
        self::assertSame(6, $sum->then(static fn(int $value): int => 2 * $value)->await());
        self::assertSame(3, $sum->await());
        self::assertSame(1, $calls);

        $failed = Futures::after($reads, static fn() => throw new RuntimeException('invalid read'));
        $failure = null;
        for ($i = 0; $i < 2; ++$i) {
            try {
                $failed->await();
                self::fail('The failed continuation must throw on every await.');
            } catch (RuntimeException $error) {
                $failure ??= $error;
                self::assertSame($failure, $error);
            }
        }
    }

    public function test_native_operations_finish_pending_work_and_keep_the_same_session(): void
    {
        $db = new Connection($this->dsn);
        $db->execute('CREATE TEMP TABLE documents (id int PRIMARY KEY)');
        self::assertSame(2, $db->copyFrom('COPY documents FROM STDIN', ["1\n2\n"]));
        $count = $db->query('SELECT count(*) FROM documents');
        $insert = $db->prepare('INSERT INTO documents VALUES (:id)');
        $insert->execute(['id' => 3]);
        self::assertInstanceOf(Result::class, $count->await());
        self::assertSame(2, $count->await()->fetchOne());

        $db->execute('DELETE FROM documents WHERE id = ?', [1]);
        $output = '';
        self::assertSame(2, $db->copyTo('COPY (SELECT id FROM documents ORDER BY id) TO STDOUT', static function (string $chunk) use (
            &$output,
        ): void {
            $output .= $chunk;
        }));
        self::assertSame("2\n3\n", $output);
        $db->query('SELECT 1 / 0');
        try {
            $db->copyFrom('COPY documents FROM STDIN', ["4\n"]);
            self::fail('Pending failures must prevent COPY.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        self::assertSame(2, $db->query('SELECT count(*) FROM documents')->await()->fetchOne());
    }

    public function test_autocommit_await_stops_at_the_requested_command_and_allows_more_submissions(): void
    {
        $db = new Connection($this->dsn);
        $order = [];
        $read = static function (int $id) use ($db, &$order): Future {
            return $db->query('SELECT ?::int', [$id])->then(static function (Result $rows) use (&$order): int {
                $value = $rows->fetchOne();
                $order[] = $value;
                return $value;
            });
        };
        $first = $read(1);
        $second = $read(2)->then(static fn(int $value): int => $value * 10);
        $third = $read(3);
        self::assertSame([], $order);
        self::assertSame(20, $second->await());
        self::assertSame(1, $first->await());
        self::assertSame([1, 2], $order);
        $read(4);
        self::assertSame(3, $third->await());
        self::assertSame([1, 2, 3], $order);
        $db->synchronize();
        self::assertSame([1, 2, 3, 4], $order);

        $last = $read(5);
        $db->synchronize();
        self::assertSame([1, 2, 3, 4, 5], $order);
        self::assertSame(5, $last->await());
    }

    public function test_begin_can_be_confirmed_without_a_first_group_and_before_synchronous_work(): void
    {
        $db = new Connection($this->dsn);
        $tx = $db->transactions();
        $db->execute('CREATE TEMP TABLE pending (id int)')->await();
        $insert = $db->prepare('INSERT INTO pending VALUES (?)');

        $tx->beginTransaction();
        $tx->commit();
        self::assertFalse($tx->isTransactionActive());

        $tx->beginTransaction();
        $insert->execute([1]);
        $tx->rollBack();

        $tx->beginTransaction();
        $db->synchronize();
        self::assertTrue($tx->isTransactionActive());
        $db->atomic(static fn() => $db->execute('INSERT INTO pending VALUES (2)'));
        $tx->commit();
        self::assertSame([[2]], $db->query('TABLE pending')->await()->fetchAllNumeric());
    }

    public function test_transaction_boundaries_switch_resolution_modes_without_closing_the_pipeline(): void
    {
        $db = new Connection($this->dsn);
        $tx = $db->transactions();
        $order = [];
        $submit = static function (int $id) use ($db, &$order): Future {
            return $db->query('SELECT ?::int', [$id])->then(static function (Result $row) use (&$order): void {
                $order[] = $row->fetchOne();
            });
        };
        $submit(1);
        self::assertSame([], $order);
        $tx->beginTransaction();
        self::assertSame([1], $order);
        $first = $submit(2);
        $submit(3);
        $first->await();
        self::assertSame([1, 2, 3], $order);
        $submit(4);
        $tx->commit();
        self::assertSame([1, 2, 3, 4], $order);
        $next = $submit(5);
        $submit(6);
        $next->await();
        self::assertSame([1, 2, 3, 4, 5], $order);
        $db->synchronize();
        self::assertSame([1, 2, 3, 4, 5, 6], $order);
    }

    public function test_rollback_drains_a_failed_group_without_masking_the_application_error(): void
    {
        $db = new Connection($this->dsn);
        $failure = new RuntimeException('abandon transaction');
        $pending = null;
        try {
            $db->transactions()->transactional(static function () use ($db, $failure, &$pending): void {
                $pending = $db->query('SELECT 1 / 0');
                throw $failure;
            });
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertNull($db->pipelineError);
        self::assertFalse($db->transactions()->isTransactionActive());
        try {
            $pending->await();
            self::fail('The failed future must retain its own error after rollback.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchOne());
        $db->synchronize();
    }

    public function test_autocommit_preserves_column_metadata_after_a_failed_bind_of_the_same_sql(): void
    {
        $db = new Connection($this->dsn);
        $last = null;
        try {
            $sql = 'SELECT ?::int AS id';
            $db->query($sql, [1]);
            $db->query($sql, ['invalid']);
            $last = $db->query($sql, [3]);
            $db->synchronize();
            self::fail('The second bind must fail.');
        } catch (PostgresException $failure) {
            self::assertSame('22P02', $failure->sqlState);
        }
        self::assertSame(['id' => 3], $last->await()->fetchAssociative());
    }

    public function test_await_resolves_whole_groups_in_command_order_and_retains_independent_values(): void
    {
        $db = new Connection($this->dsn);
        $db->transactions()->beginTransaction();
        $order = [];
        $first = $db->query('SELECT ?::int', [3]);
        $second = $db->query("SELECT '{}'::jsonb ? 'x'")->then(static function (Result $result) use (&$order): bool {
            $order[] = 'second';

            return $result->fetchOne();
        });
        $value = $first->then(static function (Result $result) use (&$order): int {
            $order[] = 'first';

            return $result->fetchOne();
        });
        $double = $value->then(static fn(int $n): int => $n * 2);
        $value->then(static function (int $n) use (&$order): void {
            $order[] = $n;
        });
        self::assertSame([], $order);
        self::assertFalse($second->await());
        self::assertSame(['first', 3, 'second'], $order);
        $last = $db->query('SELECT 5')->then(static function (Result $result) use (&$order): int {
            $order[] = 'last';

            return $result->fetchOne();
        });
        self::assertSame(6, $double->await());
        self::assertSame(6, $double->await());
        self::assertSame(3, $value->await());
        self::assertSame(['first', 3, 'second'], $order);

        $db->synchronize();
        self::assertSame(['first', 3, 'second', 'last'], $order);
        self::assertTrue($db->transactions()->isTransactionActive());
        $db->transactions()->commit();
        self::assertSame(5, $last->await());
        self::assertSame(6, $last->then(static fn(int $n): int => $n + 1)->await());
    }

    public function test_default_pipeline_validates_32_commands_before_the_next_submission(): void
    {
        $db = new Connection($this->dsn);
        $completed = 0;
        for ($i = 0; $i < 32; ++$i) {
            $db->query('SELECT 1')->then(static function () use (&$completed): void {
                ++$completed;
            });
        }
        try {
            self::assertSame(0, $completed);
            $db->query('SELECT 2');
            self::assertSame(32, $completed);
        } finally {
            $db->synchronize();
        }
    }

    public function test_ignored_validations_at_the_group_limit_prevent_the_next_submission(): void
    {
        $db = new Connection($this->dsn, pipelineSize: 2);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)')->await();

        $db->transactions()->beginTransaction();
        $read = $db->prepare('TABLE pending');
        $failure = new RuntimeException('missed row');
        $saved = null;
        try {
            $saved = $db->execute('INSERT INTO pending VALUES (1)');
            $db
                ->execute('UPDATE pending SET id = 2 WHERE id = 0')
                ->then(static fn(int $count): bool => 1 === $count)
                ->then(static function (bool $ok) use ($failure): void {
                    if (!$ok) {
                        throw $failure;
                    }
                });
            try {
                $db->execute('INSERT INTO pending VALUES (3)');
                self::fail('The next group must not start.');
            } catch (RuntimeException $error) {
                self::assertSame($failure, $error);
            }
            $db->synchronize();
            self::fail('A failed group must fail synchronization even when caught.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        try {
            $saved->await();
            self::fail('Every future in the failed group must report the same error.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([1], $read->executeQuery()->fetchAll(Result::FETCH_COLUMN));
        $db->transactions()->rollBack();
    }

    public function test_autocommit_commits_each_success_and_reports_ignored_sql_errors_at_synchronization(): void
    {
        $db = new Connection($this->dsn, pipelineSize: 2);
        $db->execute('CREATE TEMP TABLE pending (id int PRIMARY KEY)')->await();
        try {
            foreach ([1, 2, 3, 1] as $id) {
                $db->execute('INSERT INTO pending VALUES (?)', [$id]);
            }
            $db->synchronize();
            self::fail('The duplicate must fail.');
        } catch (PostgresException $failure) {
            self::assertSame('23505', $failure->sqlState);
        }
        self::assertFalse($db->transactions()->isTransactionActive());
        self::assertSame([1, 2, 3], $db->query('TABLE pending ORDER BY id')->await()->fetchAll(Result::FETCH_COLUMN));
    }

    public function test_an_aborted_transaction_still_requires_rollback_before_a_pipeline(): void
    {
        $db = new Connection($this->dsn);
        $db->transactions()->beginTransaction();
        try {
            $db->prepare('SELECT 1 / 0')->execute();
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        try {
            $db->query('SELECT 1');
            self::fail('The transaction is aborted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('rolled back', $error->getMessage());
        } finally {
            $db->transactions()->rollBack();
        }
    }

    public function test_a_callback_can_report_a_conflict_before_a_later_sql_failure(): void
    {
        $db = new Connection($this->dsn);
        $db->transactions()->beginTransaction();
        $ran = [];
        try {
            $db->query('SELECT 7')->then(static function (Result $result) use (&$ran): void {
                $ran[] = $result->fetchOne();
            });
            $db->execute('SELECT 1 WHERE FALSE')->then(static function (int $count) use ($db, &$ran): void {
                $ran[] = $count;
                throw new RuntimeException('conflict', previous: $db->pipelineError);
            });
            $db->execute('SELECT 3')->then(static function () use (&$ran): void {
                $ran[] = 'too late';
            });
            $db->query('SELECT 1 / 0');
            $db->synchronize();
            self::fail('The ignored validation must run at synchronization.');
        } catch (RuntimeException $error) {
            self::assertSame('conflict', $error->getMessage());
            $sql = $error->getPrevious();
            self::assertInstanceOf(PostgresException::class, $sql);
            self::assertSame('22012', $sql->sqlState);
            self::assertSame(3, $sql->pipelineIndex);
            self::assertSame([7, 0], $ran);
        }
        self::assertTrue($db->transactions()->isTransactionActive());
        $db->transactions()->rollBack();
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchColumn());
    }

    public function test_failed_and_skipped_commands_never_invoke_callbacks_and_prior_groups_stay_resolved(): void
    {
        $db = new Connection($this->dsn);
        $db->transactions()->beginTransaction();
        $first = null;
        try {
            $first = $db->execute('SELECT 1');
            $db->synchronize();
            $db->query('SELECT 1 / 0')->then(static fn() => self::fail('Failed command'));
            $db->query('SELECT 2')->then(static fn() => self::fail('Skipped command'));
            $db->synchronize();
            self::fail('An ignored SQL error must fail synchronization.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
            self::assertSame(0, $error->pipelineIndex);
        }
        self::assertSame(1, $first->await());
        $db->transactions()->rollBack();
    }

    public function test_values_are_encoded_at_submission_and_large_transfers_can_cross_a_group_limit(): void
    {
        $db = new Connection($this->dsn);
        $statement = 'SELECT length(?::text)';
        $value = 'a';
        $db->transactions()->beginTransaction();
        $resolved = false;
        $large = $db->query("SELECT repeat('x', 4000000)")->then(static function (Result $rows) use (
            &$resolved,
        ): Result {
            $resolved = true;
            return $rows;
        });
        $first = $db->query($statement, [$value]);
        $value = str_repeat('y', 120_000);
        for ($n = 0; $n < 8; ++$n) {
            $db->query($statement, [$value]);
        }
        // Reading ahead to unblock the server must not settle futures before Sync.
        self::assertFalse($resolved);
        $value = str_repeat('z', 140_000);
        $last = $db->query($statement, [$value]);
        self::assertTrue($resolved);
        self::assertSame(1, $first->await()->fetchOne());
        self::assertSame(str_repeat('x', 4_000_000), $large->await()->fetchOne());
        self::assertSame(140_000, $last->await()->fetchOne());
        $db->synchronize();
        $db->transactions()->rollBack();
    }

    public function test_application_errors_take_precedence_while_outstanding_commands_are_drained(): void
    {
        $db = new Connection($this->dsn);
        $db->transactions()->beginTransaction();
        $failure = new RuntimeException('application failure');
        try {
            $db->atomic(static function () use ($db, $failure): void {
                $db->query('SELECT 1 / 0');
                throw $failure;
            });
            self::fail('The application failure must escape the savepoint.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchColumn());
        $db->transactions()->rollBack();
        self::assertSame(1, $db->query('SELECT 1')->await()->fetchColumn());
    }

    public function test_pending_work_reserves_the_session_and_prevents_reentry_during_validation(): void
    {
        $db = new Connection($this->dsn);
        $statement = $db->prepare('SELECT 2');
        $result = $db->query('SELECT 4');
        try {
            $statement->execute();
            self::fail('Synchronous work cannot overtake the pipeline.');
        } catch (LogicException $error) {
            self::assertStringContainsString('busy', $error->getMessage());
        }
        $result->then(static function () use ($db): void {
            try {
                $db->query('SELECT 3');
                self::fail('Callbacks cannot submit work during synchronization.');
            } catch (LogicException $error) {
                self::assertStringContainsString('synchronizing', $error->getMessage());
            }
        });
        self::assertSame(4, $result->await()->fetchOne());
        self::assertSame(5, $db->query('SELECT 5')->await()->fetchColumn());
        self::assertFalse($db->transactions()->isTransactionActive());
    }

    public function test_automatic_synchronization_keeps_the_original_failing_command(): void
    {
        $db = new Connection($this->dsn, pipelineSize: 1);
        $first = $db->query('SELECT 1 / ?::int', [0]);
        try {
            $db->execute('SELECT ?::int', [42]);
            self::fail('Submitting the next command must report the earlier failure.');
        } catch (PostgresException $error) {
            self::assertSame('SELECT 1 / ?::int', $error->sql);
            self::assertSame([0], $error->params);
            try {
                $first->await();
                self::fail('The failed future keeps its error.');
            } catch (PostgresException $again) {
                self::assertSame($error, $again);
            }
        }
    }

    public function test_invalid_parameters_at_a_group_limit_release_the_drained_session(): void
    {
        $db = new Connection($this->dsn, pipelineSize: 1);
        $first = $db->query('SELECT 1');
        try {
            $db->query('SELECT ?::text', ["invalid\0text"]);
            self::fail('PostgreSQL text rejects zero bytes.');
        } catch (InvalidArgumentException) {
            self::assertSame(1, $first->await()->fetchOne());
            self::assertSame(2, $db->query('SELECT 2')->await()->fetchColumn());
        }
    }

    public function test_the_group_size_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Connection($this->dsn, pipelineSize: 0);
    }

    #[Group('slow')]
    public function test_autocommit_can_read_the_first_reply_while_the_second_query_needs_a_lock(): void
    {
        $db = new Connection($this->dsn);
        $observer = $this->db;
        $pid = $db->getPid();
        $observer->beginTransaction();
        $observer->query('SELECT pg_advisory_xact_lock(?::bigint)', [$pid]);
        $db->execute("SET lock_timeout = '2s'")->await();
        try {
            $first = $db->query('SELECT 1');
            $second = $db->query('SELECT 2 FROM pg_advisory_xact_lock(?::bigint)', [$pid]);
            self::assertSame(1, $first->await()->fetchOne());
        } finally {
            $observer->rollBack();
        }
        self::assertSame(2, $second->await()->fetchOne());
        $db->synchronize();
    }

    #[Group('slow')]
    public function test_postgres_is_already_waiting_on_the_lock_before_await(): void
    {
        $db = new Connection($this->dsn);
        $observer = $this->db;
        $pid = $db->getPid();
        $observer->beginTransaction();
        $observer->query('SELECT pg_advisory_xact_lock(?::bigint)', [$pid]);
        $db->transactions()->beginTransaction();
        $db->execute("SET LOCAL lock_timeout = '4s'")->await();
        try {
            $pending = $db->query('SELECT 42 FROM pg_advisory_xact_lock(?::bigint)', [$pid]);
            $deadline = hrtime(true) + 2_000_000_000;
            do {
                $waiting = $observer
                    ->query("SELECT EXISTS (SELECT FROM pg_locks WHERE pid = ? AND locktype = 'advisory' AND NOT granted)", [
                        $pid,
                    ])
                    ->fetchColumn();
                if ($waiting) {
                    break;
                }
                usleep(1_000);
            } while (hrtime(true) < $deadline);
            self::assertTrue($waiting);
        } finally {
            $observer->rollBack();
        }
        self::assertSame(42, $pending->await()->fetchOne());
        $db->synchronize();
        $db->transactions()->rollBack();
    }
}
