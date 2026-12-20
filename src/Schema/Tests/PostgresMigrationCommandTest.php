<?php

declare(strict_types=1);

namespace Ultra\Schema\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Ultra\Postgres\Session as SqlConnection;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\Migration\MigrationGenerator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;

final class PostgresMigrationCommandTest extends TestCase
{
    private ?Connection $connection = null;
    private string $schema;
    private string $directory;
    private ApplicationTester $console;

    protected function setUp(): void
    {
        parent::setUp();
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to verify migration execution.');
        }
        $this->schema = 'migration_execution_' . bin2hex(random_bytes(8));
        $this->directory = sys_get_temp_dir() . '/' . $this->schema;
        $this->connection = PostgresConnectionSupport::connection($dsn);
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema);
        $this->console = $this->createConsole($this->connection, $this->schema);
    }

    private function createConsole(Connection $connection, string $schema, ?string $service = null): ApplicationTester
    {
        $container = new ContainerBuilder();
        $bundle = new UltraBundle([new SchemaExtension()]);
        $bundle->build($container);
        $container->registerExtension($bundle->getContainerExtension());
        $container->addCompilerPass(new AddConsoleCommandPass());
        $container
            ->register($service ?? SqlConnection::class, SqlConnection::class)
            ->setSynthetic(true)
            ->setPublic(true);
        $container->setParameter('kernel.project_dir', $this->directory);
        $container->loadFromExtension('ultra', ['schema' => [
            ...(null === $service ? [] : ['connection' => $service]),
            'metadata_table' => $schema . '.migration_journal',
        ]]);
        $container->compile();
        $loader = $container->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $loader);
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader($loader);
        $tester = new ApplicationTester($application);
        self::assertSame(0, $tester->run(['command' => 'ultra:schema:migrate', '--help' => true]));
        $container->set($service ?? SqlConnection::class, PostgresTestSupport::sql($connection));

        return $tester;
    }

    protected function tearDown(): void
    {
        if (null !== $this->connection) {
            try {
                $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            } finally {
                $this->connection->close();
                new Filesystem()->remove($this->directory);
            }
        }
        parent::tearDown();
    }

    public function test_migrations_refuse_to_join_an_existing_transaction(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();
        try {
            foreach (['migrate', 'baseline', 'adopt'] as $name) {
                $arguments = 'adopt' === $name ? ['migration' => '000001-orders'] : [];
                self::assertStringContainsString('outside a transaction', $this->runCommand($name, 1, $arguments));
            }
            self::assertTrue($connection->isTransactionActive());
            self::assertSame(1, (int) $connection->fetchOne('SELECT 1'));
        } finally {
            $connection->rollBack();
        }
    }

    public function test_competing_sessions_cannot_apply_the_same_journal_and_failure_releases_the_lock(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $generator->generate(new SchemaDefinition([self::table('orders')]), 'orders');
        $key = 'ultra.schema.migrations:"' . $this->schema . '"."migration_journal"';
        $peer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        try {
            $peer->fetchOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$key]);
            $connection->executeStatement("SET lock_timeout = '50ms'");
            $this->runCommand('migrate', expectedExit: 1);
            self::assertNull($connection->fetchOne("SELECT to_regclass('migration_journal')"));
            self::assertNull($connection->fetchOne("SELECT to_regclass('orders')"));
            $peer->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);

            // The script succeeds but writing the journal must roll it back.
            $connection->executeStatement('CREATE TABLE migration_journal (
                id text PRIMARY KEY, snapshot_sha256 text, sql_sha256 text, executed_at timestamptz,
                CONSTRAINT reject_entry CHECK (false)
            )');
            self::assertStringContainsString('reject_entry', $this->runCommand('migrate', expectedExit: 1));
            self::assertFalse($connection->isTransactionActive());
            self::assertNull($connection->fetchOne("SELECT to_regclass('orders')"));
            self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM migration_journal'));
            self::assertTrue($peer->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$key]));
            $peer->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);

            $connection->executeStatement('ALTER TABLE migration_journal DROP CONSTRAINT reject_entry');
            self::assertStringContainsString('Applied 000001-orders.', $this->runCommand('migrate'));
            self::assertTrue($peer->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$key]));
        } finally {
            $peer->close();
        }
    }

    public function test_records_a_baseline_and_adopts_a_doctrine_table_with_only_a_comment(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('CREATE TABLE customers (id text PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE orders (id text PRIMARY KEY)');
        $connection->executeStatement("INSERT INTO orders VALUES ('existing')");
        $connection->executeStatement("COMMENT ON TABLE orders IS 'managed-by:doctrine'");
        $connection->executeStatement('CREATE TABLE doctrine_migration_versions (version text PRIMARY KEY)');
        $connection->executeStatement("INSERT INTO doctrine_migration_versions VALUES ('DoctrineVersion1')");

        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $customers = self::table('customers');
        $generator->initialize(new SchemaDefinition([$customers]));
        $id = $generator->generate(new SchemaDefinition([$customers, self::table('orders')]), 'adopt-orders');
        self::assertSame('000001-adopt-orders', $id);
        file_put_contents($this->file($id, 'migration.sql'), "COMMENT ON TABLE orders IS 'managed-by:ultra';\n");

        self::assertStringContainsString('000000-baseline  Baseline required', $this->runCommand('status'));
        self::assertStringContainsString('starting with a SQL migration', $this->runCommand(
            'adopt',
            expectedExit: 1,
            arguments: ['migration' => $id],
        ));
        self::assertNull($connection->fetchOne("SELECT to_regclass('migration_journal')"));
        self::assertStringContainsString('with ultra:schema:baseline', $this->runCommand('migrate', expectedExit: 1));
        self::assertStringContainsString('Recorded 000000-baseline.', $this->runCommand('baseline'));
        self::assertStringContainsString('already recorded', $this->runCommand('baseline'));
        self::assertSame('managed-by:doctrine', $connection->fetchOne("SELECT obj_description('orders'::regclass)"));
        self::assertStringContainsString('Applied 000001-adopt-orders.', $this->runCommand('migrate'));
        self::assertStringContainsString('No pending migrations.', $this->runCommand('migrate'));
        self::assertStringContainsString('000001-adopt-orders  Applied', $this->runCommand('status'));
        self::assertSame('managed-by:ultra', $connection->fetchOne("SELECT obj_description('orders'::regclass)"));
        self::assertSame('existing', $connection->fetchOne('SELECT id FROM orders'));
        self::assertSame('DoctrineVersion1', $connection->fetchOne('SELECT version FROM doctrine_migration_versions'));
        self::assertNull($connection->fetchOne(
            "SELECT sql_sha256 FROM migration_journal WHERE id = '000000-baseline'",
        ));

        file_put_contents($this->file('000000-baseline', 'snapshot.lock'), "\n", FILE_APPEND);
        self::assertStringContainsString('000000-baseline" has been modified', $this->runCommand(
            'status',
            expectedExit: 1,
        ));
    }

    public function test_adopts_only_the_initial_migration_on_existing_databases_and_applies_it_on_fresh_databases(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $orders = self::table('orders');
        $initial = $generator->generate(new SchemaDefinition([$orders]), 'initial-schema');
        $next = $generator->generate(new SchemaDefinition([$orders, self::table('invoices')]), 'add-invoices');
        self::assertSame('000001-initial-schema', $initial);
        self::assertSame('000002-add-invoices', $next);
        $initialSql = $this->file($initial, 'migration.sql');
        file_put_contents(
            $this->file($next, 'migration.sql'),
            "COMMENT ON TABLE orders IS 'managed-by:ultra';\n",
            FILE_APPEND,
        );

        $connection->executeStatement('CREATE TABLE orders (id text PRIMARY KEY)');
        $connection->executeStatement("INSERT INTO orders VALUES ('existing')");
        $connection->executeStatement("COMMENT ON TABLE orders IS 'managed-by:doctrine'");

        self::assertStringContainsString('Only the first migration', $this->runCommand(
            'adopt',
            expectedExit: 1,
            arguments: ['migration' => $next],
        ));
        self::assertNull($connection->fetchOne("SELECT to_regclass('migration_journal')"));
        self::assertStringContainsString('Adopted 000001-initial-schema', $this->runCommand('adopt', arguments: [
            'migration' => $initial,
        ]));
        self::assertSame('managed-by:doctrine', $connection->fetchOne("SELECT obj_description('orders'::regclass)"));
        self::assertSame(
            hash_file('sha256', $initialSql),
            $connection->fetchOne('SELECT sql_sha256 FROM migration_journal'),
        );
        self::assertStringContainsString('requires an empty migration journal', $this->runCommand(
            'adopt',
            expectedExit: 1,
            arguments: ['migration' => $initial],
        ));
        self::assertStringContainsString('Applied 000002-add-invoices.', $this->runCommand('migrate'));
        self::assertSame('existing', $connection->fetchOne('SELECT id FROM orders'));
        self::assertSame('managed-by:ultra', $connection->fetchOne("SELECT obj_description('orders'::regclass)"));
        self::assertSame('invoices', $connection->fetchOne("SELECT to_regclass('invoices')::text"));

        $fresh = $this->schema . '_fresh';
        $existingConsole = $this->console;
        $connection->executeStatement('CREATE SCHEMA ' . $fresh);
        try {
            $connection->executeStatement('SET search_path TO ' . $fresh);
            $this->console = $this->createConsole($connection, $fresh, 'app.migrations_connection');
            $output = $this->runCommand('migrate');
            self::assertStringContainsString('Applied 000001-initial-schema.', $output);
            self::assertStringContainsString('Applied 000002-add-invoices.', $output);
            self::assertSame('orders', $connection->fetchOne("SELECT to_regclass('orders')::text"));
            self::assertSame('invoices', $connection->fetchOne("SELECT to_regclass('invoices')::text"));
        } finally {
            $this->console = $existingConsole;
            $connection->executeStatement('DROP SCHEMA ' . $fresh . ' CASCADE');
            $connection->executeStatement('SET search_path TO ' . $this->schema);
        }

        file_put_contents($initialSql, "\n", FILE_APPEND);
        self::assertStringContainsString('000001-initial-schema" has been modified', $this->runCommand(
            'status',
            expectedExit: 1,
        ));
    }

    public function test_applies_expand_and_contract_on_either_side_of_a_backfill(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $generator->generate(new SchemaDefinition([self::table('orders')]), 'initial-schema');
        $this->runCommand('migrate');
        $connection->insert('orders', ['id' => 'order-1']);

        $replacement = new SchemaDefinition([self::table('orders_v2')]);
        $generator->generate($replacement, 'expand');
        $this->runCommand('migrate');
        $connection->executeStatement('INSERT INTO orders_v2 (id) SELECT id FROM orders');
        self::assertSame(['order-1'], $connection->fetchFirstColumn('SELECT id FROM orders'));

        $generator->generate($replacement, 'contract', allowDestructive: true);
        $this->runCommand('migrate');
        self::assertNull($connection->fetchOne("SELECT to_regclass('orders')"));
        self::assertSame(['order-1'], $connection->fetchFirstColumn('SELECT id FROM orders_v2'));
    }

    public function test_removing_an_extension_requirement_advances_history_and_keeps_the_extension_installed(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $generator->generate(new SchemaDefinition([], requiredExtensions: ['pg_trgm']), 'require-extension');
        $this->runCommand('migrate');

        $target = new SchemaDefinition([]);
        self::assertNull($generator->generate($target, 'defer-forgetting-extension'));
        self::assertSame('000002-forget-extension', $generator->generate(
            $target,
            'forget-extension',
            allowDestructive: true,
        ));
        self::assertNull($generator->generate($target, 'unchanged'));
        $this->runCommand('validate');
        self::assertStringContainsString('Applied 000002-forget-extension.', $this->runCommand('migrate'));
        self::assertSame(
            'pg_trgm',
            $connection->fetchOne("SELECT extname FROM pg_extension WHERE extname = 'pg_trgm'"),
        );
    }

    public function test_destructive_migration_removes_an_obsolete_check_and_column_without_losing_rows(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $table = self::table('cache_refresh_work');
        $legacy = new SchemaDefinition([new TableDefinition(
            $table->id,
            columns: [...$table->columns, new ColumnDefinition('phase', type: ColumnType::Text)],
            primaryKey: $table->primaryKey,
            checks: ['cache_refresh_phase' => "phase IN ('building', 'live')"],
        )]);
        $generator->generate($legacy, 'legacy-schema');
        $this->runCommand('migrate');
        $connection->insert('cache_refresh_work', ['id' => 'daily', 'phase' => 'building']);

        $target = new SchemaDefinition([new TableDefinition(
            $table->id,
            columns: [...$table->columns, new ColumnDefinition('status', type: ColumnType::Text, nullable: true)],
            primaryKey: $table->primaryKey,
        )]);
        self::assertSame('000002-add-status', $generator->generate($target, 'add-status'));
        $this->runCommand('migrate');
        self::assertSame(
            [['id' => 'daily', 'phase' => 'building', 'status' => null]],
            $connection->fetchAllAssociative('SELECT * FROM cache_refresh_work'),
        );
        self::assertSame(
            'cache_refresh_phase',
            $connection->fetchOne(
                "SELECT conname FROM pg_constraint WHERE conrelid = 'cache_refresh_work'::regclass AND contype = 'c'",
            ),
        );

        self::assertSame('000003-remove-phase', $generator->generate($target, 'remove-phase', allowDestructive: true));
        $this->runCommand('validate');
        $this->runCommand('migrate');
        self::assertSame(
            [['id' => 'daily', 'status' => null]],
            $connection->fetchAllAssociative('SELECT * FROM cache_refresh_work'),
        );
        self::assertFalse($connection->fetchOne(
            "SELECT conname FROM pg_constraint WHERE conrelid = 'cache_refresh_work'::regclass AND contype = 'c'",
        ));
        self::assertNull($generator->generate($target, 'unchanged'));
    }

    public function test_targeted_replacement_reuses_a_sql_name_and_preserves_other_pending_removals(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $table = self::table('work');
        $legacy = new SchemaDefinition([new TableDefinition(
            $table->id,
            columns: [
                ...$table->columns,
                new ColumnDefinition('legacy_phase', 'phase', ColumnType::Text),
                new ColumnDefinition('legacy_note', type: ColumnType::Text),
            ],
            primaryKey: $table->primaryKey,
            checks: ['phase_valid' => "phase IN ('building', 'live')", 'id_valid' => "id <> ''"],
        )]);
        $generator->generate($legacy, 'legacy-schema');
        $this->runCommand('migrate');
        $connection->insert('work', ['id' => 'daily', 'phase' => 'building', 'legacy_note' => 'keep']);

        $target = new SchemaDefinition([new TableDefinition(
            $table->id,
            columns: [...$table->columns, new ColumnDefinition('status', 'phase', ColumnType::Int32, nullable: true)],
            primaryKey: $table->primaryKey,
        )]);
        self::assertSame('000002-replace-phase', $generator->generate(
            $target,
            'replace-phase',
            authorizations: ['column:work.legacy_phase', 'check:work.phase_valid'],
        ));
        $this->runCommand('validate');
        $this->runCommand('migrate');
        self::assertSame(
            [['id' => 'daily', 'legacy_note' => 'keep', 'phase' => null]],
            $connection->fetchAllAssociative('SELECT * FROM work'),
        );
        self::assertSame(
            ['id_valid'],
            $connection->fetchFirstColumn(
                "SELECT conname FROM pg_constraint WHERE conrelid = 'work'::regclass AND contype = 'c'",
            ),
        );
        self::assertNull($generator->generate($target, 'continue-expanding'));
    }

    public function test_targeted_drop_is_rolled_back_when_postgresql_finds_a_retained_check_dependency(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $table = self::table('work');
        $legacy = new SchemaDefinition([new TableDefinition(
            $table->id,
            columns: [...$table->columns, new ColumnDefinition('phase', type: ColumnType::Text)],
            primaryKey: $table->primaryKey,
            checks: ['phase_valid' => <<<'SQL'
                U&"ph\0061se" <> ''
                SQL],
        )]);
        $generator->generate($legacy, 'legacy-schema');
        $this->runCommand('migrate');
        $connection->insert('work', ['id' => 'daily', 'phase' => 'building']);

        $generator->generate(new SchemaDefinition([$table]), 'remove-phase', authorizations: ['column:work.phase']);
        self::assertStringContainsString('retained check phase_valid depends on it', $this->runCommand(
            'migrate',
            expectedExit: 1,
        ));
        self::assertSame('building', $connection->fetchOne("SELECT phase FROM work WHERE id = 'daily'"));
        self::assertSame(['000001-legacy-schema'], $connection->fetchFirstColumn('SELECT id FROM migration_journal'));
    }

    public function test_preserves_committed_entries_and_retries_a_failed_migration(): void
    {
        $connection = $this->connection;
        self::assertInstanceOf(Connection::class, $connection);
        $generator = new MigrationGenerator($this->directory . '/migrations/schema');
        $accounts = self::table('accounts');
        self::assertSame('000001-create-accounts', $generator->generate(
            new SchemaDefinition([$accounts]),
            'create-accounts',
        ));
        $second = $generator->generate(new SchemaDefinition([$accounts, self::table('invoices')]), 'create-invoices');
        self::assertSame('000002-create-invoices', $second);
        $path = $this->file($second, 'migration.sql');
        $sql = file_get_contents($path);
        self::assertIsString($sql);
        $sql .= <<<'SQL'
            CREATE FUNCTION invoice_count() RETURNS bigint LANGUAGE sql AS $ultra_script$
            SELECT count(*) FROM invoices;
            $ultra_script$;
            SQL;
        file_put_contents($path, $sql . "\n");
        file_put_contents($path, 'COMMIT;', FILE_APPEND);

        self::assertStringContainsString('Migration "000002-create-invoices" failed', $this->runCommand(
            'migrate',
            expectedExit: 1,
        ));
        self::assertSame('accounts', $connection->fetchOne("SELECT to_regclass('accounts')::text"));
        self::assertNull($connection->fetchOne("SELECT to_regclass('invoices')"));
        self::assertSame(['000001-create-accounts'], $connection->fetchFirstColumn('SELECT id FROM migration_journal'));

        file_put_contents($path, $sql);
        self::assertStringContainsString('Applied 000002-create-invoices.', $this->runCommand('migrate'));
        self::assertSame('invoices', $connection->fetchOne("SELECT to_regclass('invoices')::text"));
        self::assertSame(0, (int) $connection->fetchOne('SELECT invoice_count()'));
        file_put_contents($path, "\n", FILE_APPEND);
        self::assertStringContainsString('000002-create-invoices" has been modified', $this->runCommand(
            'migrate',
            expectedExit: 1,
        ));
        new Filesystem()->remove(dirname($path));
        self::assertStringContainsString('root snapshot does not match', $this->runCommand('status', expectedExit: 1));
    }

    /** @param array<string, string> $arguments */
    private function runCommand(string $name, int $expectedExit = 0, array $arguments = []): string
    {
        $result = $this->console->run(['command' => 'ultra:schema:' . $name] + $arguments);
        $output = $this->console->getDisplay();
        self::assertSame($expectedExit, $result, $output);

        return $output;
    }

    private function file(string $id, string $file): string
    {
        return $this->directory . '/migrations/schema/' . $id . '/' . $file;
    }

    private static function table(string $name): TableDefinition
    {
        return new TableDefinition(
            $name,
            columns: [new ColumnDefinition('id', type: ColumnType::Text)],
            primaryKey: ['id'],
        );
    }
}
