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

    public function test_the_complete_package_runs_without_development_dependencies(): void
    {
        $manifest = [
            'name' => 'ultra-verification/consumer',
            'repositories' => [[
                'type' => 'path',
                'url' => dirname(__DIR__, 3),
                'options' => ['symlink' => false, 'versions' => ['ultra/ultra' => 'dev-main']],
            ]],
            'require' => [
                'ultra/ultra' => 'dev-main',
                'ultra/coordination' => 'dev-main',
                'ultra/coordination-postgres' => 'dev-main',
            ],
            'config' => ['allow-plugins' => false],
        ];
        $this->runConsumer($manifest, 'smoke.php');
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

    public function test_postgres_runtime_compiles_without_in_memory_storage(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/postgres-runtime-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/event-store-postgres' => '*',
                'ultra/message-handling-postgres-queue' => '*',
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
            ],
        ], 'testing-in-memory.php');
    }

    public function test_coordination_runtime_installs_without_symfony(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/coordination-runtime-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/coordination' => '*',
                'ultra/in-memory-storage' => '*',
            ],
        ], 'coordination-runtime.php');
    }

    public function test_coordination_compiles_with_dependency_injection_without_the_bundle_or_console(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/coordination-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/container' => '*',
                'ultra/coordination' => '*',
                'ultra/in-memory-storage' => '*',
            ],
        ], 'coordination-dependency-injection.php');
    }

    public function test_projection_contributes_to_coordination_without_the_bundle_or_console(): void
    {
        $this->runConsumer([
            'name' => 'ultra-verification/projection-consumer',
            'repositories' => [['type' => 'path', 'url' => dirname(__DIR__, 3) . '/src/*/*']],
            'minimum-stability' => 'dev',
            'prefer-stable' => true,
            'require' => [
                'ultra/coordination' => '*',
                'ultra/in-memory-storage' => '*',
                'ultra/projection' => '*',
            ],
        ], 'projection-coordination.php');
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

        $application = new Process([PHP_BINARY, $this->directory . '/smoke.php'], $this->directory);
        static::assertSame(0, $application->run(), $application->getOutput() . $application->getErrorOutput());
        static::assertStringContainsString('Consumer smoke passed.', $application->getOutput());
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }
}
