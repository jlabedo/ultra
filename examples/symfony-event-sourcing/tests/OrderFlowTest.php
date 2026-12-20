<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\PlaceOrder;
use App\Command\ShipOrder;
use App\Kernel;
use App\Projection\OrderSummarySchema;
use App\Schema;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Ultra\CacheRefresh\RefreshReceipt;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\Postgres\PostgresException;
use Ultra\Projection_Postgres\PostgresProjectionRefresh;
use Ultra\UnitOfWork\UnitOfWork;

/** @internal */
final class OrderFlowTest extends KernelTestCase
{
    private Connection $connection;
    private string $schema;
    private MediatorInterface $mediator;

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->schema = 'example_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema);
        $container->get(Schema::class)->create();
        $this->mediator = $container->get(MediatorInterface::class);
    }

    public function test_commands_share_pending_history_and_projection_resumes_and_rebuilds(): void
    {
        self::getContainer()
            ->get(UnitOfWork::class)
            ->run(function (): void {
                $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
                $this->mediator->send(new ShipOrder('order-1'));
                self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM event_store_events'));
            });
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM event_store_events'));
        self::assertSame([], $this->rows());

        // A new kernel represents another console invocation / projection worker.
        $this->restartKernel();
        $worker = self::getContainer()->get(RefreshWorker::class);
        self::assertSame(2, $worker->drain());
        self::assertSame([['id' => 'order-1', 'customer' => 'Ada', 'status' => 'shipped']], $this->rows());
        self::assertSame(0, $worker->drain());

        $this->mediator->send(new PlaceOrder('order-2', 'Grace'));
        self::assertSame(2, $worker->drain());
        self::assertCount(2, $this->rows());
    }

    public function test_decisions_use_persisted_state_and_reject_invalid_transitions(): void
    {
        $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
        $this->restartKernel();
        $this->mediator->send(new ShipOrder('order-1'));
        $this->restartKernel();

        foreach ([
            new ShipOrder('missing'),
            new PlaceOrder('order-1', 'Duplicate'),
            new ShipOrder('order-1'),
        ] as $command) {
            try {
                $this->mediator->send($command);
                self::fail('The invalid transition must fail.');
            } catch (\DomainException) {
                self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM event_store_events'));
            }
        }
    }

    public function test_the_shared_console_worker_satisfies_a_command_receipt_from_another_kernel(): void
    {
        $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
        $refresh = self::getContainer()->get(PostgresProjectionRefresh::class);
        $tracking = $refresh->tracking();
        $family = 'order_summary';
        $capture = $tracking->capture(fn() => $this->mediator->send(new ShipOrder('order-1')), expect: [$family]);
        self::assertNotNull($capture->receipt);
        $token = $capture->receipt->toString();
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($capture->receipt, 0));
        self::assertSame([], $this->rows());

        $this->restartKernel();
        self::assertInstanceOf(Kernel::class, self::$kernel);
        $command = new Application(self::$kernel)->find('ultra:cache-refresh:drain');
        $tester = new CommandTester($command);
        $tester->execute(['family' => $family]);

        $tester->assertCommandIsSuccessful();
        $this->restartKernel();
        self::assertSame(RefreshWaitResult::Reached, self::getContainer()
            ->get(PostgresProjectionRefresh::class)
            ->tracking()
            ->await(RefreshReceipt::fromString($token), 0));
        self::assertSame([['id' => 'order-1', 'customer' => 'Ada', 'status' => 'shipped']], $this->rows());
    }

    public function test_a_synchronous_command_can_refresh_its_own_projection_before_reading(): void
    {
        $container = self::getContainer();
        $tracking = $container->get(RefreshWorker::class)->tracking();
        $capture = $tracking->capture(fn() => $this->mediator->send(new PlaceOrder(
            'order-1',
            'Ada',
        )), expect: ['order_summary']);
        self::assertNotNull($capture->receipt);
        self::assertSame([], $this->rows());

        self::assertSame(RefreshWaitResult::Reached, $tracking->await($capture->receipt, 500));
        self::assertSame([['id' => 'order-1', 'customer' => 'Ada', 'status' => 'placed']], $this->rows());
    }

    public function test_failed_work_discards_events_and_activity_and_runner_can_be_reused(): void
    {
        try {
            self::getContainer()
                ->get(UnitOfWork::class)
                ->run(function (): void {
                    $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
                    $this->mediator->send(new PlaceOrder('order-1', 'Duplicate'));
                });
            self::fail('The duplicate order must fail.');
        } catch (\DomainException) {
            self::assertSame(
                [],
                self::getContainer()->get(EventStore::class)->load(StreamQuery::all())->await()->events,
            );
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cache_refresh_request'));
        }
        $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
        self::assertSame(2, self::getContainer()->get(RefreshWorker::class)->drain());
        self::assertCount(1, $this->rows());
    }

    public function test_activity_failure_rolls_back_the_event_append(): void
    {
        $this->connection->executeStatement(
            'ALTER TABLE cache_refresh_request ADD CONSTRAINT reject_activity CHECK (id < 0)',
        );
        try {
            $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
            self::fail('The activity write must fail.');
        } catch (PostgresException $failure) {
            self::assertSame('23514', $failure->sqlState);
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM event_store_events'));
            self::assertSame(
                [],
                self::getContainer()->get(EventStore::class)->load(StreamQuery::all())->await()->events,
            );
        }
        $this->connection->executeStatement('ALTER TABLE cache_refresh_request DROP CONSTRAINT reject_activity');
        $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
        self::assertSame(2, self::getContainer()->get(RefreshWorker::class)->drain());
    }

    public function test_tag_checkpoint_failure_rolls_back_flushed_rows_and_same_worker_can_retry(): void
    {
        $this->mediator->send(new PlaceOrder('order-1', 'Ada'));
        $before = $this->connection->fetchOne("SELECT encode(cursor,'hex') FROM cache_refresh_work");
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION reject_checkpoint() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Checkpoint unavailable';
            END $$
            SQL);
        $this->connection->executeStatement(
            'CREATE TRIGGER checkpoint_failure BEFORE INSERT OR UPDATE ON cache_refresh_tag_cursor FOR EACH ROW EXECUTE FUNCTION reject_checkpoint()',
        );
        $worker = self::getContainer()->get(RefreshWorker::class);
        self::assertTrue($worker->processOne());
        self::assertStringContainsString(
            'Checkpoint unavailable',
            $this->connection->fetchOne('SELECT last_error FROM cache_refresh_request WHERE tag IS NOT NULL'),
        );
        self::assertSame([], $this->rows());
        self::assertSame($before, $this->connection->fetchOne("SELECT encode(cursor,'hex') FROM cache_refresh_work"));
        self::assertFalse(self::getContainer()->get(OrderSummarySchema::ORDER_SUMMARY)->hasPendingChanges());

        $this->connection->executeStatement('DROP TRIGGER checkpoint_failure ON cache_refresh_tag_cursor');
        $this->connection->executeStatement("UPDATE cache_refresh_request SET retry_at = '-infinity'");
        self::assertSame(2, $worker->drain());
        self::assertCount(1, $this->rows());
    }

    private function restartKernel(): void
    {
        $this->connection->close();
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema);
        $this->mediator = self::getContainer()->get(MediatorInterface::class);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM order_summary ORDER BY id');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('SET search_path TO public');
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
        parent::tearDown();
    }
}
