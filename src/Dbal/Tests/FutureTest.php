<?php

declare(strict_types=1);

namespace Ultra\Dbal\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Ultra\Dbal\DatabaseException;
use Ultra\Dbal\Future;
use Ultra\Dbal\Result;
use Ultra\Dbal_Postgres\Connection as Native;
use Ultra\Postgres\Connection;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres\Tests\PostgresTestCase;

final class FutureTest extends PostgresTestCase
{
    public function test_autocommit_await_stops_at_the_requested_command_and_allows_more_submissions(): void
    {
        $db = new Native($this->db);
        $order = [];
        $read = static function (int $id) use ($db, &$order): Future {
            return $db->query('SELECT ?::int', [$id])->then(static function (Result $rows) use (&$order): int {
                $value = $rows->fetchOne();
                $order[] = $value;
                return $value;
            });
        };
        $last = $db->pipeline(static function () use ($db, $read, &$order): Future {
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

            return $read(5);
        });
        self::assertSame([1, 2, 3, 4, 5], $order);
        self::assertSame(5, $last->await());
    }

    public function test_transaction_boundaries_switch_resolution_modes_without_closing_the_pipeline(): void
    {
        $db = new Native($this->db);
        $tx = $db->transactions();
        $order = [];
        $submit = static function (int $id) use ($db, &$order): Future {
            return $db->query('SELECT ?::int', [$id])->then(static function (Result $row) use (&$order): void {
                $order[] = $row->fetchOne();
            });
        };
        $db->pipeline(static function () use ($db, $submit, $tx, &$order): void {
            $db->pipeline(static fn() => $submit(1));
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
        });
        self::assertSame([1, 2, 3, 4, 5, 6], $order);
    }

    public function test_rollback_drains_a_failed_group_without_masking_the_application_error(): void
    {
        $db = new Native($this->db);
        $failure = new RuntimeException('abandon transaction');
        $db->pipeline(static function () use ($db, $failure): void {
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
            } catch (DatabaseException $error) {
                self::assertSame('22012', $error->sqlState);
            }
            self::assertSame(1, $db->query('SELECT 1')->await()->fetchOne());
        });
    }

    public function test_autocommit_preserves_column_metadata_after_a_failed_bind_of_the_same_sql(): void
    {
        $db = new Native($this->db);
        $last = null;
        try {
            $db->pipeline(static function () use ($db, &$last): void {
                $sql = 'SELECT ?::int AS id';
                $db->query($sql, [1]);
                $db->query($sql, ['invalid']);
                $last = $db->query($sql, [3]);
            });
            self::fail('The second bind must fail.');
        } catch (DatabaseException $failure) {
            self::assertSame('22P02', $failure->sqlState);
        }
        self::assertSame(['id' => 3], $last->await()->fetchAssociative());
    }

    public function test_await_resolves_whole_groups_in_command_order_and_retains_independent_values(): void
    {
        $this->db->beginTransaction();
        $order = [];
        $db = new Native($this->db);
        $last = $db->pipeline(static function () use ($db, &$order): Future {
            $first = $db->query('SELECT ?::int', [3]);
            $second = $db->query("SELECT '{}'::jsonb ? 'x'")->then(static function (Result $result) use (
                &$order,
            ): bool {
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

            return $last;
        });
        self::assertSame(['first', 3, 'second', 'last'], $order);
        self::assertTrue($this->db->inTransaction());
        $this->db->commit();
        self::assertSame(5, $last->await());
        self::assertSame(6, $last->then(static fn(int $n): int => $n + 1)->await());
    }

    public function test_ignored_validations_at_the_group_limit_prevent_the_next_submission(): void
    {
        $this->db->exec('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        $this->db->beginTransaction();
        $failure = new RuntimeException('missed row');
        $saved = null;
        try {
            $db = new Native($this->db, 2);
            $db->pipeline(static function () use ($db, $failure, &$saved): void {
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
            });
            self::fail('A failed group must fail the scope even when caught.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        try {
            $saved->await();
            self::fail('Every future in the failed group must report the same error.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame([1], $this->db->query('TABLE pending')->fetchAll(\Ultra\Postgres\Result::FETCH_COLUMN));
        $this->db->rollBack();
    }

    public function test_autocommit_commits_each_success_and_reports_ignored_sql_errors_on_exit(): void
    {
        $this->db->exec('CREATE TEMP TABLE pending (id int PRIMARY KEY)');
        try {
            $db = new Native($this->db, 2);
            $db->pipeline(static function () use ($db): void {
                foreach ([1, 2, 3, 1] as $id) {
                    $db->execute('INSERT INTO pending VALUES (?)', [$id]);
                }
            });
            self::fail('The duplicate must fail.');
        } catch (DatabaseException $failure) {
            self::assertSame('23505', $failure->sqlState);
        }
        self::assertFalse($this->db->inTransaction());
        self::assertSame(
            [1, 2, 3],
            $this->db->query('TABLE pending ORDER BY id')->fetchAll(\Ultra\Postgres\Result::FETCH_COLUMN),
        );
    }

    public function test_an_aborted_transaction_still_requires_rollback_before_a_pipeline(): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->query('SELECT 1 / 0');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        try {
            new Native($this->db)->pipeline(static fn() => self::fail('The transaction is aborted.'));
        } catch (LogicException $error) {
            self::assertStringContainsString('rolled back', $error->getMessage());
        } finally {
            $this->db->rollBack();
        }
    }

    public function test_a_callback_can_report_a_conflict_before_a_later_sql_failure(): void
    {
        $this->db->beginTransaction();
        $ran = [];
        try {
            $db = new Native($this->db);
            $db->pipeline(static function () use ($db, &$ran): void {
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
            });
            self::fail('The ignored validation must run on exit.');
        } catch (RuntimeException $error) {
            self::assertSame('conflict', $error->getMessage());
            $sql = $error->getPrevious()?->getPrevious();
            self::assertInstanceOf(PostgresException::class, $sql);
            self::assertSame('22012', $sql->sqlState);
            self::assertSame(3, $sql->pipelineIndex);
            self::assertSame([7, 0], $ran);
        }
        self::assertTrue($this->db->inTransaction());
        $this->db->rollBack();
        self::assertSame(1, $this->db->query('SELECT 1')->fetchColumn());
    }

    public function test_failed_and_skipped_commands_never_invoke_callbacks_and_prior_groups_stay_resolved(): void
    {
        $this->db->beginTransaction();
        $first = null;
        try {
            $db = new Native($this->db);
            $db->pipeline(static function () use ($db, &$first): void {
                $first = $db->execute('SELECT 1');
                $db->synchronize();
                $db->query('SELECT 1 / 0')->then(static fn() => self::fail('Failed command'));
                $db->query('SELECT 2')->then(static fn() => self::fail('Skipped command'));
            });
            self::fail('An ignored SQL error must fail the scope.');
        } catch (DatabaseException $error) {
            self::assertSame('22012', $error->sqlState);
            self::assertSame(0, $error->getPrevious()->pipelineIndex);
        }
        self::assertSame(1, $first->await());
        $this->db->rollBack();
    }

    public function test_values_are_encoded_at_submission_and_large_transfers_can_cross_a_group_limit(): void
    {
        $statement = 'SELECT length(?::text)';
        $value = 'a';
        $this->db->beginTransaction();
        $db = new Native($this->db);
        $db->pipeline(static function () use ($db, $statement, &$value): void {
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
        });
        $this->db->rollBack();
    }

    public function test_application_errors_take_precedence_while_outstanding_commands_are_drained(): void
    {
        $this->db->beginTransaction();
        $failure = new RuntimeException('application failure');
        try {
            $db = new Native($this->db);
            $db->pipeline(static function () use ($db, $failure): void {
                $db->query('SELECT 1 / 0');
                throw $failure;
            });
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame('22012', $this->db->errorCode());
        $this->db->rollBack();
        self::assertSame(1, $this->db->query('SELECT 1')->fetchColumn());
    }

    public function test_the_scope_reserves_the_session_and_prevents_reentry_during_validation(): void
    {
        $db = new Native($this->db);
        $db->pipeline(function () use ($db): void {
            $result = $db->query('SELECT 4');
            try {
                $this->db->query('SELECT 2');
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
        });
        self::assertFalse($this->db->inTransaction());
    }

    public function test_the_group_size_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Native($this->db, 0);
    }

    #[Group('slow')]
    public function test_autocommit_can_read_the_first_reply_while_the_second_query_needs_a_lock(): void
    {
        $observer = new Connection($this->dsn);
        $pid = $this->db->getPid();
        $observer->beginTransaction();
        $observer->query('SELECT pg_advisory_xact_lock(?::bigint)', [$pid]);
        $this->db->exec("SET lock_timeout = '2s'");
        $db = new Native($this->db);
        $db->pipeline(static function () use ($db, $observer, $pid): void {
            try {
                $first = $db->query('SELECT 1');
                $second = $db->query('SELECT 2 FROM pg_advisory_xact_lock(?::bigint)', [$pid]);
                self::assertSame(1, $first->await()->fetchOne());
            } finally {
                $observer->rollBack();
            }
            self::assertSame(2, $second->await()->fetchOne());
        });
    }

    #[Group('slow')]
    public function test_postgres_is_already_waiting_on_the_lock_before_await(): void
    {
        $observer = new Connection($this->dsn);
        $pid = $this->db->getPid();
        $observer->beginTransaction();
        $observer->query('SELECT pg_advisory_xact_lock(?::bigint)', [$pid]);
        $this->db->beginTransaction();
        $this->db->exec("SET LOCAL lock_timeout = '4s'");
        $db = new Native($this->db);
        $db->pipeline(static function () use ($db, $observer, $pid): void {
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
        });
        $this->db->rollBack();
    }
}
