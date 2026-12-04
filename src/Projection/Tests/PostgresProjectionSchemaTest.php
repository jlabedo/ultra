<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\Filesystem\Filesystem;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\QueueExtension;
use Ultra\Projection\Bundle\ProjectionExtension;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Tests\Support\StubProjection;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;
use Ultra\UnitOfWork\UnitOfWorkExtension;

require_once __DIR__ . '/Support/Fixtures.php';

final class PostgresProjectionSchemaTest extends TestCase
{
    public function test_symfony_generates_and_renames_the_tables_used_by_postgres_projections(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to verify the generated projection tables.');
        }

        $suffix = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir() . '/ultra_projection_schema_' . $suffix;
        mkdir($directory);
        $parameters = new DsnParser()->parse($dsn);
        $parameters['driver'] = 'pdo_pgsql';
        $connection = DriverManager::getConnection($parameters);

        try {
            $first = $this->generate($directory, 'create-storage');

            $connection->beginTransaction();
            $connection->executeStatement('CREATE SCHEMA projection_schema_' . $suffix);
            $connection->executeStatement('SET LOCAL search_path TO projection_schema_' . $suffix);
            $creation = file_get_contents($directory . '/migrations/000001-create-storage/migration.sql');
            self::assertIsString($creation);
            $connection->executeStatement($creation);

            self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM cache_refresh_work'));
            self::assertSame(0, (int) $connection->fetchOne('SELECT count(*) FROM notifications_messages'));
            $first->set('test.connection', $connection);
            $register = new CommandTester($first->get('console.command_loader')->get('ultra:projection:register'));
            self::assertSame(0, $register->execute(['projection-id' => 'stub_projection']));
            self::assertSame(0, $register->execute(['projection-id' => 'stub_projection']));
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM notifications_messages'));
            $transactions = $first->get('test.transactions');
            self::assertInstanceOf(DbalTransactionManager::class, $transactions);
            self::assertTrue($transactions->isTransactionActive());
            $before = $first->get('test.projection_implementation');
            self::assertInstanceOf(PostgresProjectionImplementation::class, $before);
            self::assertSame('building', $connection->fetchOne('SELECT phase FROM cache_refresh_work'));
            self::assertStringNotContainsString('coordinator_lease', $creation);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
            new Filesystem()->remove($directory);
        }
    }

    private function generate(string $directory, string $name, ?string $tablePrefix = null): Container
    {
        $builder = new ContainerBuilder();
        $bundle = new UltraBundle([
            new SchemaExtension(),
            new UnitOfWorkExtension(),
            new QueueExtension(),
            new ProjectionExtension(),
        ]);
        $bundle->build($builder);
        $builder->registerExtension($bundle->getContainerExtension());
        $builder->addCompilerPass(new AddConsoleCommandPass());
        $builder->setParameter('kernel.project_dir', $directory);
        $builder->register(UltraNormalizer::class, UltraNormalizer::class);
        $builder->register(StubProjection::class, StubProjection::class)->setAutoconfigured(true);
        $builder->register(EventStore::class, InMemoryEventStore::class);
        $builder->register('test.connection', Connection::class)->setSynthetic(true)->setPublic(true);
        $builder->setAlias('database_connection', 'test.connection');
        $builder->setAlias('test.projection_implementation', ProjectionImplementationInterface::class)->setPublic(true);
        $builder->setAlias('test.transactions', TransactionManager::class)->setPublic(true);

        $postgres = [];
        if (null !== $tablePrefix) {
            $postgres = ['connection' => 'test.connection', 'table_prefix' => $tablePrefix];
        }
        $builder->loadFromExtension('ultra', [
            'schema' => ['migrations_directory' => 'migrations'],
            'projection' => ['postgres' => $postgres],
            'async_queue' => ['postgres' => ['table_prefix' => 'notifications_']],
        ]);
        $builder->compile();

        $class = 'ProjectionSchemaContainer' . bin2hex(random_bytes(8));
        $file = $directory . '/' . $class . '.php';
        file_put_contents($file, new PhpDumper($builder)->dump(['class' => $class]));
        require $file;
        $container = new $class();
        $loader = $container->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $loader);

        $console = new Application();
        $console->setAutoExit(false);
        $console->setCommandLoader($loader);
        $tester = new ApplicationTester($console);
        $arguments = ['command' => 'ultra:schema:generate', 'name' => $name];
        // The synthetic connection is unset until after generation.
        self::assertSame(0, $tester->run($arguments), $tester->getDisplay());

        return $container;
    }
}
