<?php

declare(strict_types=1);

namespace ComplianceExample\Tests;

use ComplianceExample\Requirements;
use ComplianceExample\Runtime;
use ComplianceExample\Schema;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\Testing\PostgresConnectionSupport;

final class ComplianceFlowTest extends TestCase
{
    private Connection $connection;
    private string $dsn;
    private string $schema;
    private Runtime $runtime;

    protected function setUp(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run compliance Postgres tests.');
        }
        $this->dsn = $dsn;
        $this->connection = PostgresConnectionSupport::sharedConnection($dsn, self::class);
        $this->schema = 'compliance_test_' . bin2hex(random_bytes(8));
        $this->connection->transactional(function (Connection $connection): void {
            $connection->executeStatement('CREATE SCHEMA ' . $this->schema);
            $connection->executeStatement('SET search_path TO ' . $this->schema);
            Schema::install($connection);
        });
        $this->runtime = new Runtime($this->connection, subjectBatchSize: 1, environment: 'test');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            PostgresConnectionSupport::resetSharedConnection($this->connection);
            $this->connection->executeStatement('RESET search_path');
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
        }
    }

    public function test_install_creates_the_mapped_table_keys_and_indexes_in_column_order(): void
    {
        self::assertSame(
            [
                ['compliance_eligibility_by_qualification', false, false, 'account_id,qualification_id,subject_id'],
                ['compliance_eligibility_pkey',             true,  true,  'account_id,subject_id,qualification_id'],
                ['compliance_evidence_by_type',             false, false, 'account_id,subject_id,document_type'],
                ['compliance_evidence_pkey',                true,  true,  'account_id,subject_id,evidence_id'],
                ['compliance_qualifications_pkey',          true,  true,  'account_id,qualification_id'],
            ],
            $this->connection->fetchAllNumeric(<<<'SQL'
                SELECT index_class.relname, idx.indisprimary, idx.indisunique,
                       string_agg(col.attname, ',' ORDER BY key_columns.position)
                FROM pg_index idx
                JOIN pg_class table_class ON table_class.oid = idx.indrelid
                JOIN pg_class index_class ON index_class.oid = idx.indexrelid
                CROSS JOIN LATERAL unnest(idx.indkey) WITH ORDINALITY AS key_columns(column_number, position)
                JOIN pg_attribute col ON col.attrelid = table_class.oid AND col.attnum = key_columns.column_number
                WHERE table_class.relnamespace = current_schema()::regnamespace
                  AND table_class.relname IN ('compliance_eligibility', 'compliance_evidence', 'compliance_qualifications')
                GROUP BY index_class.relname, idx.indisprimary, idx.indisunique
                ORDER BY index_class.relname
                SQL),
        );
    }

    public function test_source_projection_and_materialization_advance_separately(): void
    {
        $compliance = $this->runtime->compliance;
        $queries = $this->runtime->queries;
        $compliance->define('acme', 'base', new Requirements([['passport', 'id'], ['insurance']]));
        $this->runtime->worker->drain();
        self::assertSame([], $queries->subjects('acme', 'base'));

        $compliance->provide('acme', 'ada', 'p-1', 'passport');
        $compliance->provide('acme', 'ada', 'i-1', 'insurance');
        self::assertSame([], $queries->qualifications('acme', 'ada'));

        $this->runtime->worker->processOne();
        self::assertSame(['ada'], $this->runtime->reference->subjects('acme', 'base'));
        self::assertSame([], $queries->subjects('acme', 'base'));
        $this->runtime->worker->drain();
        self::assertSame(['ada'], $queries->subjects('acme', 'base'));
        self::assertSame(['base'], $queries->qualifications('acme', 'ada'));

        $compliance->withdraw('acme', 'ada', 'i-1');
        $this->runtime->worker->processOne();
        self::assertSame([], $this->runtime->reference->qualifications('acme', 'ada'));
        self::assertSame(['ada'], $queries->subjects('acme', 'base'));
        $this->runtime->worker->drain();
        self::assertSame([], $queries->subjects('acme', 'base'));
        self::assertSame([], $queries->qualifications('acme', 'ada'));
        self::assertSame(0, $this->runtime->worker->drain());
    }

    public function test_a_restarted_worker_finishes_refreshing_both_accounts(): void
    {
        foreach (['acme', 'other'] as $account) {
            $this->runtime->compliance->define($account, 'base', new Requirements([['insurance']]));
            $this->runtime->compliance->provide($account, 'ada', 'proof', 'insurance');
        }
        $this->runtime->worker->drain();
        foreach (['acme', 'other'] as $account) {
            self::assertSame(['ada'], $this->runtime->queries->subjects($account, 'base'));
            $this->runtime->compliance->withdraw($account, 'ada', 'proof');
        }
        self::assertTrue($this->runtime->worker->processOne());
        self::assertTrue($this->runtime->worker->processOne());
        self::assertEqualsCanonicalizing([[], ['ada']], [
            $this->runtime->queries->subjects('acme', 'base'),
            $this->runtime->queries->subjects('other', 'base'),
        ]);
        $connection = PostgresConnectionSupport::connection($this->dsn);
        try {
            $connection->executeStatement('SET search_path TO ' . $this->schema);
            self::assertSame(2, new Runtime($connection)->worker->drain());
        } finally {
            $connection->close();
        }
        self::assertSame([], $this->runtime->queries->subjects('acme', 'base'));
        self::assertSame([], $this->runtime->queries->subjects('other', 'base'));
    }

    public function test_a_tag_refresh_catches_up_the_account_before_the_traversal_advances(): void
    {
        $compliance = $this->runtime->compliance;
        $queries = $this->runtime->queries;
        $reference = $this->runtime->reference;
        $compliance->define('acme', 'base', new Requirements([['insurance']]));
        $compliance->provide('acme', 'ada', 'proof', 'insurance');
        $this->runtime->worker->drain();
        self::assertSame(['ada'], $queries->subjects('acme', 'base'));
        $cursor =
            fn() => $this->connection->fetchOne("SELECT encode(cursor, 'hex') FROM cache_refresh_work WHERE family = ?", [
                \ComplianceExample\SourceProjection::NAME,
            ]);
        $before = $cursor();

        $this->runtime->work->run(static function () use ($compliance): void {
            // Lin would fall on the second page of the global traversal.
            $compliance->withdraw('acme', 'ada', 'proof');
            for ($index = 0; $index < 99; ++$index) {
                $compliance->provide('acme', 'ada', 'passport-' . $index, 'passport');
            }
            $compliance->provide('acme', 'lin', 'proof', 'insurance');
        });

        self::assertTrue($this->runtime->worker->processOne());
        self::assertSame(['lin'], $reference->subjects('acme', 'base'));
        self::assertSame($before, $cursor());
        self::assertTrue($this->runtime->worker->processOne());
        self::assertSame(['lin'], $queries->subjects('acme', 'base'));
        $this->runtime->worker->drain();
        self::assertNotSame($before, $cursor());
        self::assertSame(['lin'], $reference->subjects('acme', 'base'));
        self::assertSame(['lin'], $queries->subjects('acme', 'base'));
    }

    public function test_the_refresh_command_processes_projection_and_eligibility_batches(): void
    {
        $this->runtime->compliance->define('acme', 'base', new Requirements([['insurance']]));
        $this->runtime->compliance->provide('acme', 'ada', 'proof', 'insurance');

        $tester = new CommandTester($this->runtime->commands->get('ultra:cache-refresh:drain'));
        $tester->execute(['family' => \ComplianceExample\SourceProjection::NAME]);
        $tester->assertCommandIsSuccessful();
        self::assertSame([], $this->runtime->queries->qualifications('acme', 'ada'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertSame(['ada'], $this->runtime->queries->subjects('acme', 'base'));
    }

    public function test_projection_consumes_evidence_created_and_withdrawn_in_one_batch(): void
    {
        $this->runtime->compliance->provide('acme', 'ada', 'proof', 'passport');
        $this->runtime->compliance->withdraw('acme', 'ada', 'proof');

        self::assertTrue($this->runtime->worker->processOne());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM compliance_evidence'));
        self::assertTrue($this->runtime->worker->processOne());
        self::assertFalse($this->runtime->worker->processOne());
    }

    public function test_a_new_qualification_and_a_withdrawal_share_the_flushed_source_snapshot(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        $compliance->provide('acme', 'ada', 'proof', 'passport');
        $compliance->provide('acme', 'lin', 'proof', 'passport');
        $this->runtime->worker->drain();
        $this->runtime->work->run(static function () use ($compliance): void {
            $compliance->withdraw('acme', 'ada', 'proof');
            $compliance->define('acme', 'new', new Requirements([['passport']]));
        });
        self::assertTrue($this->runtime->worker->processOne(\ComplianceExample\SourceProjection::NAME));
        self::assertSame(['base', 'new'], $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT work_key::jsonb ->> 1 FROM cache_refresh_request r
            JOIN cache_refresh_work w ON w.id = r.work
            WHERE tag = 'ada' ORDER BY 1
            SQL));
        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        $restarted->worker->drain();
        foreach (['base', 'new'] as $qualification) {
            self::assertSame(['lin'], $restarted->queries->subjects('acme', $qualification));
        }
    }

    public function test_partial_recalculation_respects_alternatives_and_removes_the_last_match(): void
    {
        $compliance = $this->runtime->compliance;
        $queries = $this->runtime->queries;
        $compliance->define('acme', 'base', new Requirements([['passport', 'id'], ['insurance']]));
        $compliance->define('acme', 'insured', new Requirements([['insurance']]));
        $compliance->provide('acme', 'ada', 'p-1', 'passport');
        $compliance->provide('acme', 'ada', 'p-2', 'passport');
        $compliance->provide('acme', 'ada', 'id-1', 'id');
        $compliance->provide('acme', 'ada', 'i-1', 'insurance');
        $compliance->provide('acme', 'lin', 'id-1', 'id');
        $compliance->provide('acme', 'lin', 'i-1', 'insurance');
        $compliance->provide('acme', 'sam', 'p-1', 'passport');
        $compliance->provide('acme', 'sam', 'i-1', 'insurance');
        $compliance->withdraw('acme', 'sam', 'i-1');
        $this->runtime->worker->drain();
        self::assertSame(['ada', 'lin'], $queries->subjects('acme', 'base'));

        $compliance->withdraw('acme', 'ada', 'p-1');
        $compliance->withdraw('acme', 'ada', 'id-1');
        $this->runtime->worker->processOne();
        self::assertSame(3, $this->runtime->worker->drain());
        self::assertSame(['base', 'insured'], $queries->qualifications('acme', 'ada'));

        $compliance->withdraw('acme', 'ada', 'p-2');
        $this->runtime->worker->drain();
        self::assertSame(['lin'], $queries->subjects('acme', 'base'));
        self::assertSame(['ada', 'lin'], $queries->subjects('acme', 'insured'));
        self::assertSame(['insured'], $queries->qualifications('acme', 'ada'));
        self::assertSame([], $queries->qualifications('acme', 'sam'));
    }

    public function test_initial_build_resumes_in_a_new_runtime_and_publishes_readiness_at_completion(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        foreach (['ada', 'lin', 'sam'] as $subject) {
            $compliance->provide('acme', $subject, 'p-1', 'passport');
        }
        foreach (['ada', 'sam'] as $subject) {
            $compliance->provide('acme', $subject, 'i-1', 'insurance');
        }
        $this->runtime->worker->drain();
        self::assertSame(['ada', 'lin', 'sam'], $this->runtime->queries->subjects('acme', 'base'));

        $compliance->define('acme', 'base_v2', new Requirements([['passport'], ['insurance']]));
        $this->runtime->worker->processOne();
        $this->assertQualificationBuilding('base_v2');
        self::assertTrue($this->runtime->worker->processOne());
        $this->assertQualificationBuilding('base_v2');
        self::assertSame(['base'], $this->runtime->queries->qualifications('acme', 'ada'));

        // A subject added behind the initial scan's cursor is picked up by its own invalidation.
        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        $restarted->compliance->provide('acme', 'aa', 'p-1', 'passport');
        $restarted->compliance->provide('acme', 'aa', 'i-1', 'insurance');
        $restarted->worker->drain();
        self::assertSame(['aa', 'ada', 'sam'], $restarted->queries->subjects('acme', 'base_v2'));
        self::assertSame(['aa', 'ada', 'lin', 'sam'], $restarted->queries->subjects('acme', 'base'));
        self::assertSame(['base', 'base_v2'], $restarted->queries->qualifications('acme', 'ada'));
        self::assertSame(['base'], $restarted->queries->qualifications('acme', 'lin'));
    }

    public function test_a_withdrawal_behind_the_cursor_survives_restart(): void
    {
        $compliance = $this->runtime->compliance;
        foreach (['ada', 'lin', 'sam'] as $subject) {
            $compliance->provide('acme', $subject, 'p-1', 'passport');
        }
        $this->runtime->worker->drain();
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        self::assertTrue($this->runtime->worker->processOne()); // Register the work.
        $compliance->withdraw('acme', 'ada', 'p-1');
        self::assertTrue($this->runtime->worker->processOne()); // Scan Ada before the withdrawal is projected.
        self::assertSame(['ada'], $this->connection->fetchFirstColumn('SELECT subject_id FROM compliance_eligibility'));
        self::assertTrue($this->runtime->worker->processOne()); // Invalidate Ada behind the cursor.
        $this->assertQualificationBuilding('base');
        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        $restarted->worker->drain();
        self::assertSame(['lin', 'sam'], $restarted->queries->subjects('acme', 'base'));
        self::assertSame(
            $restarted->reference->subjects('acme', 'base'),
            $restarted->queries->subjects('acme', 'base'),
        );
    }

    public function test_requirements_of_an_existing_qualification_cannot_be_changed(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Use a new identifier to define another version of this qualification.');
        $compliance->define('acme', 'base', new Requirements([['insurance']]));
    }

    public function test_commands_read_pending_evidence_and_discard_it_when_the_work_fails(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->define('acme', 'base', new Requirements([['passport']]));

        $failure = new \RuntimeException('Abort the application work.');
        try {
            $this->runtime->work->run(static function () use ($compliance, $failure): void {
                $compliance->provide('acme', 'ada', 'p-1', 'passport');
                $compliance->withdraw('acme', 'ada', 'p-1');

                throw $failure;
            });
            self::fail('The work must propagate its failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        $restarted->compliance->provide('acme', 'ada', 'p-1', 'passport');
        self::assertTrue($restarted->worker->processOne());
        $restarted->worker->drain();
        self::assertSame(['ada'], $restarted->queries->subjects('acme', 'base'));

        $compliance->withdraw('acme', 'ada', 'p-1');
        self::assertTrue($this->runtime->worker->processOne());
        $this->runtime->worker->drain();
        self::assertSame([], $this->runtime->queries->subjects('acme', 'base'));
    }

    public function test_accounts_with_the_same_local_ids_refresh_independently(): void
    {
        $compliance = $this->runtime->compliance;
        $queries = $this->runtime->queries;
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        $compliance->define('other', 'base', new Requirements([['insurance']]));
        $compliance->provide('acme', 'ada', 'proof', 'passport');
        $compliance->provide('other', 'ada', 'proof', 'insurance');
        $this->runtime->worker->drain();
        self::assertSame(['ada'], $queries->subjects('acme', 'base'));
        self::assertSame(['base'], $queries->qualifications('other', 'ada'));

        self::assertSame(['ada'], $queries->subjects('other', 'base'));
        $compliance->withdraw('acme', 'ada', 'proof');
        $this->runtime->worker->drain();
        self::assertSame([], $queries->subjects('acme', 'base'));
        self::assertSame(['ada'], $queries->subjects('other', 'base'));
    }

    public function test_a_failed_invalidation_rolls_back_source_rows_and_retries_the_event(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        $compliance->provide('acme', 'ada', 'p-1', 'passport');
        $this->runtime->worker->drain();
        self::assertSame(['ada'], $this->runtime->queries->subjects('acme', 'base'));

        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION reject_after_source_withdrawal() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.tag = 'ada' AND NOT EXISTS (
                    SELECT 1 FROM compliance_evidence
                    WHERE account_id = 'acme' AND subject_id = 'ada' AND evidence_id = 'p-1'
                ) THEN
                    RAISE check_violation USING MESSAGE = 'Invalidation refused after source withdrawal';
                END IF;
                RETURN NEW;
            END $$
            SQL);
        $this->connection->executeStatement(
            'CREATE TRIGGER reject_ada BEFORE INSERT ON cache_refresh_request
             FOR EACH ROW EXECUTE FUNCTION reject_after_source_withdrawal()',
        );
        $compliance->withdraw('acme', 'ada', 'p-1');
        self::assertTrue($this->runtime->worker->processOne());
        self::assertStringContainsString(
            'Invalidation refused',
            (string) $this->connection->fetchOne('SELECT last_error FROM cache_refresh_request WHERE failures > 0'),
        );
        self::assertSame(['ada'], $this->runtime->reference->subjects('acme', 'base'));
        self::assertSame(0, $this->runtime->worker->drain());
        $this->connection->executeStatement('DROP TRIGGER reject_ada ON cache_refresh_request');
        $this->connection->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');

        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        $restarted->worker->processOne();
        self::assertSame([], $restarted->reference->subjects('acme', 'base'));
        $restarted->worker->drain();
        self::assertSame([], $restarted->queries->subjects('acme', 'base'));
    }

    public function test_a_failed_publication_preserves_initial_build_progress_for_retry(): void
    {
        $compliance = $this->runtime->compliance;
        $compliance->provide('acme', 'ada', 'p-1', 'passport');
        $compliance->provide('acme', 'lin', 'p-1', 'passport');
        $this->runtime->worker->drain();
        $compliance->define('acme', 'base', new Requirements([['passport']]));
        self::assertTrue($this->runtime->worker->processOne(\ComplianceExample\SourceProjection::NAME));
        self::assertTrue($this->runtime->worker->processOne(\ComplianceExample\ComplianceSchema::ELIGIBILITY));

        $this->connection->executeStatement(
            'ALTER TABLE compliance_qualifications ADD CONSTRAINT reject_readiness CHECK (NOT ready)',
        );
        self::assertTrue($this->runtime->worker->processOne(\ComplianceExample\ComplianceSchema::ELIGIBILITY));
        self::assertStringContainsString(
            'reject_readiness',
            (string) $this->connection->fetchOne('SELECT last_error FROM cache_refresh_request WHERE failures > 0'),
        );
        $this->assertQualificationBuilding('base');
        self::assertSame(
            ['ada'],
            $this->connection->fetchFirstColumn('SELECT subject_id FROM compliance_eligibility ORDER BY subject_id'),
        );
        $this->connection->executeStatement('ALTER TABLE compliance_qualifications DROP CONSTRAINT reject_readiness');

        $this->connection->executeStatement('UPDATE cache_refresh_request SET retry_at = now()');
        $restarted = new Runtime($this->connection, subjectBatchSize: 1);
        self::assertTrue($restarted->worker->processOne(\ComplianceExample\ComplianceSchema::ELIGIBILITY));
        self::assertSame(['ada', 'lin'], $restarted->queries->subjects('acme', 'base'));
        self::assertSame(1, $restarted->worker->drain(\ComplianceExample\SourceProjection::NAME));
        self::assertSame(0, $restarted->worker->drain());
    }

    private function assertQualificationBuilding(string $qualification): void
    {
        try {
            $this->runtime->queries->subjects('acme', $qualification);
            self::fail('An unfinished build must not look like a completed query.');
        } catch (\DomainException $exception) {
            self::assertSame('Qualification is still building.', $exception->getMessage());
        }
    }
}
