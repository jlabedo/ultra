<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\Filesystem\Filesystem;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore_Postgres\LockStrategy\SharedExclusiveLockStrategy;
use Ultra\Postgres\Session as SqlConnection;
use Ultra\Postgres_Doctrine\Connection as DoctrineConnection;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\SymfonyBundle\UltraBundle;

final class PostgresEventStoreSchemaTest extends TestCase
{
    #[DataProvider('implementations')]
    public function test_symfony_migration_installs_the_configured_event_store(
        ?string $variant,
        ?string $strategy,
        string $function,
    ): void {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to verify Event Store migrations.');
        }

        $suffix = bin2hex(random_bytes(8));
        $directory = sys_get_temp_dir() . '/ultra_event_store_schema_' . $suffix;
        mkdir($directory);
        $schema = 'event_store_schema_' . $suffix;
        $parameters = new DsnParser()->parse($dsn);
        $parameters['driver'] = 'pdo_pgsql';
        $connection = DriverManager::getConnection($parameters);

        try {
            $builder = new ContainerBuilder();
            $bundle = new UltraBundle([new SchemaExtension()]);
            $bundle->build($builder);
            $builder->registerExtension($bundle->getContainerExtension());
            $builder->addCompilerPass(new AddConsoleCommandPass());
            $builder->setParameter('kernel.project_dir', $directory);
            $builder->register('test.connection', Connection::class)->setSynthetic(true)->setPublic(true);
            $builder->setAlias('database_connection', 'test.connection');
            $builder->register('test.sql', DoctrineConnection::class)->setAutowired(true);
            $builder->setAlias(Connection::class, 'test.connection');
            $builder->setAlias(SqlConnection::class, 'test.sql');
            $builder->register('test.lock_strategy', SharedExclusiveLockStrategy::class);
            $builder->setAlias('test.event_store', EventStore::class)->setPublic(true);

            $postgres = null === $variant ? [] : ['variant' => $variant];
            $prefix = 'event_store_';
            if (null !== $strategy) {
                $prefix = 'journal_';
                $postgres += [
                    'connection' => 'test.sql',
                    'table_prefix' => $prefix,
                    'lock_strategy' => $strategy,
                ];
            }
            $builder->loadFromExtension('ultra', ['event_store' => ['postgres' => $postgres]]);
            $builder->compile();

            $class = 'EventStoreMigrationContainer' . $suffix;
            $file = $directory . '/container.php';
            file_put_contents($file, new PhpDumper($builder)->dump(['class' => $class]));
            require $file;
            $container = new $class();
            $loader = $container->get('console.command_loader');
            self::assertInstanceOf(CommandLoaderInterface::class, $loader);
            $application = new Application();
            $application->setAutoExit(false);
            $application->setCommandLoader($loader);

            $tester = new ApplicationTester($application);
            $arguments = ['command' => 'ultra:schema:generate', 'name' => 'create-event-store'];
            // The Event Store's synthetic connection is still unset.
            self::assertSame(0, $tester->run($arguments), $tester->getDisplay());
            self::assertSame(0, $tester->run($arguments), $tester->getDisplay());
            self::assertStringContainsString('No schema changes.', $tester->getDisplay());

            $sql = file_get_contents($directory . '/migrations/schema/000001-create-event-store/migration.sql');
            self::assertIsString($sql);
            self::assertStringContainsString(sprintf('CREATE FUNCTION "%s%s"', $prefix, $function), $sql);
            self::assertStringContainsString(
                sprintf('CREATE INDEX "%1$sevents_xid_sequence_idx" ON "%1$sevents" ("xid", "sequence")', $prefix),
                $sql,
            );
            if ('hstore' === $variant) {
                self::assertStringContainsString('CREATE EXTENSION IF NOT EXISTS "hstore"', $sql);
                self::assertStringContainsString('CREATE EXTENSION IF NOT EXISTS "btree_gin"', $sql);
                self::assertStringContainsString('USING "gin"', $sql);
            } else {
                self::assertStringContainsString(sprintf('CREATE TABLE "%sevent_domain_ids"', $prefix), $sql);
                self::assertStringNotContainsString('CREATE EXTENSION', $sql);
                self::assertStringNotContainsString('"bucket" smallint', $sql);
                self::assertStringNotContainsString('event_domain_ids_bucket_idx', $sql);
            }

            $connection->beginTransaction();
            $connection->executeStatement('CREATE SCHEMA ' . $schema);
            $connection->executeStatement('SET LOCAL search_path TO ' . $schema . ', public');
            $connection->executeStatement($sql);
            $container->set('test.connection', $connection);
            $store = $container->get('test.event_store');
            self::assertInstanceOf(EventStore::class, $store);

            $query = StreamQuery::forStream(new DomainIdentifier('order', '42'))->ofTypes('Placed');
            $condition = $store->load($query)->await()->appendCondition();
            $metadata = [
                'message_id' => 'e460e346-5ab0-4bdb-b7a4-e73062ec7e65',
                'correlation_id' => '41e1bddf-60b1-42b3-99fb-f82bc84d222c',
                'causation_id' => '27853025-21ef-4aa3-981a-057510d936a5',
            ];
            $store->append([new Event('Placed', ['total' => 17], ['order' => '42'], metadata: $metadata)], $condition);
            $row = $connection->fetchAssociative(sprintf(
                'SELECT message_id, correlation_id, causation_id, metadata FROM %sevents',
                $prefix,
            ));
            self::assertSame($metadata + ['metadata' => null], $row);
            foreach (array_keys($metadata) as $column) {
                self::assertStringContainsString(sprintf('"%s" uuid', $column), strtolower($sql));
            }
            self::assertSame(['total' => 17], $store->load($query)->await()->events[0]->payload);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
            new Filesystem()->remove($directory);
        }
    }

    /** @return iterable<string, array{?string, ?string, string}> */
    public static function implementations(): iterable
    {
        yield 'default store and strategy' => [null, null, 'acquire_multi_xact'];
        yield 'hstore/default strategy' => ['hstore', null, 'acquire_multi_xact'];
        yield 'hstore/bucket' => ['hstore', 'bucket', 'acquire_multi_xact'];
        yield 'query-streams/default strategy' => ['query-streams', null, 'acquire_multi_xact'];
        yield 'query-streams/shared-exclusive' => ['query-streams', 'shared-exclusive', 'acquire_advisory_locks'];
        yield 'query-streams/strategy service' => ['query-streams', 'test.lock_strategy', 'acquire_advisory_locks'];
    }
}
