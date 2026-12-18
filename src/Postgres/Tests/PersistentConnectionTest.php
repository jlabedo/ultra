<?php

declare(strict_types=1);

namespace Ultra\Postgres\Tests;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Postgres\Connection;
use Ultra\Postgres\Internal\Startup;
use Ultra\Postgres\PostgresException;
use Ultra\Postgres_DBAL\Driver;

final class PersistentConnectionTest extends PostgresTestCase
{
    protected function tearDown(): void
    {
        Connection::clearPersistentConnections();
    }

    public function test_rebuilt_symfony_containers_reuse_the_backend_and_expire_previous_handles(): void
    {
        $first = $this->container();
        $dbal = $first->get('db');
        $native = $dbal->getNativeConnection();
        $pid = $dbal->fetchOne('SELECT pg_backend_pid()');
        $old = $native->prepare('SELECT 1');
        $dbal->close();
        $first->reset();

        $second = $this->container();
        $fresh = $second->get('db');
        self::assertNotSame($dbal, $fresh);
        self::assertNotSame($native, $fresh->getNativeConnection());
        self::assertSame($pid, $fresh->fetchOne('SELECT pg_backend_pid()'));
        $statement = $fresh->prepare('SELECT 2');
        try {
            $old->execute();
            self::fail('A previous borrower cannot use the new statement with the same name.');
        } catch (PostgresException $error) {
            self::assertSame('08003', $error->sqlState);
        }
        unset($old);
        $native->close();
        self::assertSame(2, $statement->executeQuery()->fetchOne());

        $fresh->close();
        self::assertSame($pid, $fresh->fetchOne('SELECT pg_backend_pid()'));
    }

    public function test_release_resets_aborted_transactions_and_session_state_before_the_next_test(): void
    {
        $connection = $this->persistent();
        $pid = $connection->getPid();
        $name = $connection->parameterStatus('application_name');
        $connection->exec("SET application_name = 'previous_test'");
        $connection->exec('CREATE TEMP TABLE previous_test (id int)');
        $connection->exec('LISTEN previous_test');
        $connection->exec("NOTIFY previous_test, 'queued'");
        $connection->exec("SELECT pg_advisory_lock({$pid})");
        $connection->beginTransaction();
        try {
            $connection->pipeline(['SELECT 1', 'SELECT 1 / 0']);
            self::fail('Expected an aborted transaction.');
        } catch (PostgresException $error) {
            self::assertSame('22012', $error->sqlState);
        }
        $connection->close();
        self::assertTrue($this->db->query("SELECT pg_try_advisory_lock({$pid})")->fetchColumn());
        $this->db->exec("SELECT pg_advisory_unlock({$pid})");

        $next = $this->persistent();
        self::assertSame($pid, $next->getPid());
        self::assertFalse($next->inTransaction());
        self::assertSame('00000', $next->errorCode());
        self::assertSame($name, $next->parameterStatus('application_name'));
        self::assertFalse($next->getNotify());
        self::assertSame([], $next->query('SELECT pg_listening_channels()')->fetchAll());
        self::assertNull($next->query("SELECT to_regclass('pg_temp.previous_test')")->fetchColumn());
        self::assertSame(42, $next->pipeline(['SELECT 42'])[0]->fetchColumn());
    }

    public function test_simultaneous_connections_are_exclusive_and_idle_reuse_is_opt_in(): void
    {
        $first = $this->persistent();
        $pid = $first->getPid();
        $other = $this->persistent();
        self::assertNotSame($pid, $other->getPid());
        unset($first);
        $other->close();

        $config = Startup::options($this->dsn);
        unset($config['persistent']);
        $default = new Connection($config);
        self::assertFalse($default->getAttribute(Connection::ATTR_PERSISTENT));
        self::assertNotSame($pid, $default->getPid());
        $different = new Connection([...$config, 'application_name' => 'different'], options: [
            Connection::ATTR_PERSISTENT => true,
        ]);
        self::assertNotSame($pid, $different->getPid());
        $same = $this->persistent();
        self::assertSame($pid, $same->getPid());
        Connection::clearPersistentConnections();
        self::assertSame($pid, $same->query('SELECT pg_backend_pid()')->fetchColumn());
        $same->close();
        Connection::clearPersistentConnections();
        self::assertNotSame($pid, $this->persistent()->getPid());
    }

    public function test_driver_options_enable_reuse_without_an_explicit_dbal_close(): void
    {
        $params = [
            ...Startup::options($this->dsn),
            'driverClass' => Driver::class,
            'driverOptions' => [Connection::ATTR_PERSISTENT => true],
        ];
        unset($params['persistent']);
        $dbal = DriverManager::getConnection($params);
        $pid = $dbal->fetchOne('SELECT pg_backend_pid()');
        $dbal->beginTransaction();
        unset($dbal);

        $dbal = DriverManager::getConnection($params);
        self::assertSame($pid, $dbal->fetchOne('SELECT pg_backend_pid()'));
        self::assertFalse($dbal->getNativeConnection()->inTransaction());
    }

    public function test_terminated_idle_session_is_replaced_before_the_next_command(): void
    {
        $connection = $this->persistent();
        $pid = $connection->getPid();
        $connection->close();
        self::assertTrue($this->db->query('SELECT pg_terminate_backend(?, 5000)', [$pid])->fetchColumn());

        $replacement = $this->persistent();
        self::assertNotSame($pid, $replacement->query('SELECT pg_backend_pid()')->fetchColumn());
    }

    private function persistent(): Connection
    {
        return new Connection($this->dsn, options: [Connection::ATTR_PERSISTENT => true]);
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container
            ->register('db', DbalConnection::class)
            ->setFactory([DriverManager::class, 'getConnection'])
            ->setArguments([[...Startup::options($this->dsn), 'driverClass' => Driver::class, 'persistent' => true]])
            ->setPublic(true);
        $container->compile();

        return $container;
    }
}
