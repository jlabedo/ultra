<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @internal Verifies dependency installation in a separate application with Composer. */
#[Group('slow')]
final class ComposerConsumerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ultra_composer_consumer_' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0o777, true);
    }

    public function test_the_complete_package_runs_on_native_postgres_without_doctrine_or_dev_dependencies(): void
    {
        $this->runConsumer($this->completePackage(), 'smoke.php');
    }

    public function test_the_complete_package_shares_doctrine_transactions_when_dbal_is_requested(): void
    {
        $manifest = $this->completePackage();
        $manifest['require']['doctrine/dbal'] = '^4.0';
        $this->runConsumer($manifest, 'doctrine.php');
    }

    /** @return array{require: array<string, string>, ...} */
    private function completePackage(): array
    {
        return [
            'name' => 'ultra-verification/consumer',
            'repositories' => [[
                'type' => 'path',
                'url' => dirname(__DIR__, 3),
                'options' => ['symlink' => false, 'versions' => ['ultra/ultra' => 'dev-main']],
            ]],
            'require' => [
                'ultra/ultra' => 'dev-main',
            ],
            'config' => ['allow-plugins' => false],
        ];
    }

    public function test_the_doctrine_adapter_runs_without_postgres_or_a_unit_of_work(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Enable pdo_sqlite to exercise the standalone Doctrine adapter.');
        }
        $this->runConsumer([
            'name' => 'ultra-verification/doctrine-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['ultra/dbal-doctrine' => '*'],
        ], 'doctrine-sqlite.php');
    }

    public function test_sql_composes_queries_without_a_database_package(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/sql-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'require' => ['ultra/sql' => '*'],
        ], 'sql.php');
    }

    public function test_schema_generates_and_validates_history_without_a_database_adapter(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/offline-schema-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['ultra/schema' => '*'],
        ], 'offline-schema.php');
    }

    public function test_schema_commands_apply_migrations_on_a_native_session_without_doctrine(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/native-schema-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/dbal-postgres' => '*',
                'ultra/schema' => '*',
                'ultra/symfony-bundle' => '*',
            ],
        ], 'native-schema.php');
    }

    public function test_mapped_table_installs_with_schema_and_writes_without_projection(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/mapped-table-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['ultra/mapped-table' => '*'],
        ], 'mapped-table.php');
    }

    public function test_mapped_table_flushes_on_the_native_session_without_doctrine(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/native-mapped-table-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['ultra/mapped-table' => '*', 'ultra/dbal-postgres' => '*'],
        ], 'native-mapped-table.php');
    }

    public function test_event_store_validates_native_appends_without_doctrine(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/native-event-store-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => ['ultra/event-store-postgres' => '*', 'ultra/dbal-postgres' => '*'],
        ], 'native-event-store.php');
    }

    public function test_native_projection_recovers_a_failed_worker_batch_without_doctrine(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/native-projection-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/dbal-postgres' => '*',
                'ultra/event-store-postgres' => '*',
                'ultra/events' => '*',
                'ultra/mapper-compiler' => '*',
                'ultra/projection-postgres' => '*',
            ],
        ], 'native-projection.php');
    }

    public function test_native_outbox_delivers_erased_references_without_doctrine(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/native-outbox-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/dbal-postgres' => '*',
                'ultra/mapper-compiler' => '*',
                'ultra/message-handling-postgres-queue' => '*',
                'ultra/personal-data-postgres' => '*',
            ],
        ], 'native-outbox.php');
    }

    public function test_postgres_runtime_compiles_without_in_memory_storage_or_a_queue(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/postgres-runtime-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/dbal-doctrine' => '*',
                'ultra/event-store-postgres' => '*',
                'ultra/projection-postgres' => '*',
            ],
        ], 'postgres-runtime.php');
    }

    public function test_in_memory_testing_compiles_with_dependency_injection_without_config_or_http_kernel(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/in-memory-testing-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'symfony/dependency-injection' => '8.1.*',
                'ultra/testing-in-memory' => '*',
                'ultra/stateful-message-handling' => '*',
            ],
        ], 'testing-in-memory.php');
    }

    public function test_projection_compiles_without_the_bundle_or_console(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/projection-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/in-memory-storage' => '*',
                'ultra/projection' => '*',
            ],
        ], 'projection-runtime.php');
    }

    /** @param array<string, mixed> $manifest */
    private function runConsumer(array $manifest, string $script): void
    {
        file_put_contents(
            $this->directory . '/composer.json',
            json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
        );
        copy(__DIR__ . '/Fixtures/ComposerConsumer/' . $script, $this->directory . '/smoke.php');

        $installation = new Process(
            ['composer', 'install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist'],
            $this->directory,
            ['COMPOSER_HOME' => $this->directory . '/composer-home', 'COMPOSER_AUTH' => '{}'],
            timeout: 180,
        );
        static::assertSame(0, $installation->run(), $installation->getOutput() . $installation->getErrorOutput());

        $application = new Process([PHP_BINARY, $this->directory . '/smoke.php'], $this->directory, [
            'ULTRA_TEST_POSTGRES_DSN' => getenv('ULTRA_TEST_POSTGRES_DSN'),
        ]);
        static::assertSame(0, $application->run(), $application->getOutput() . $application->getErrorOutput());
        static::assertStringContainsString('Consumer smoke passed.', $application->getOutput());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }
}
