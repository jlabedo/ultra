<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\CacheRefresh\Traversal;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\InMemory\InMemoryStorage;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\AsyncEnvelope;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\Testing\InMemory\WithInMemoryTestSession;
use Ultra\Testing\Tests\Support\InMemorySessionKernel;
use Ultra\Testing\Tests\Support\SessionFlushCheck;
use Ultra\Testing\Tests\Support\SessionNotification;
use Ultra\Testing\Tests\Support\SessionNotifier;
use Ultra\Testing\Tests\Support\SessionProjection;
use Ultra\Testing\Tests\Support\SessionRecordingEventStore;
use Ultra\Testing\Tests\Support\SessionTransactionalProjection;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;
use Ultra\UnitOfWork\UnitOfWork;

/** @internal */
#[CoversNamespace('Ultra\\Testing\\InMemory')]
final class InMemoryTestSessionTest extends TestCase
{
    use WithInMemoryTestSession;

    private InMemorySessionKernel $kernel;
    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir() . '/ultra_in_memory_' . bin2hex(random_bytes(8));
        $this->kernel = new InMemorySessionKernel('test', $this->cacheDirectory);
        $this->kernel->boot();
        // The hook must have opened the session before a test uses a service in setUp().
        $this->service(EventStore::class);
    }

    protected function tearDown(): void
    {
        try {
            $this->kernel->shutdown();
        } finally {
            new Filesystem()->remove($this->cacheDirectory);
        }
    }

    public function test_a_reboot_recreates_the_adapters_with_the_container_clock_and_keeps_their_data(): void
    {
        $storage = $this->service(InMemoryStorage::class);
        $firstClock = $this->service(ClockInterface::class);
        self::assertInstanceOf(StatickClock::class, $firstClock);
        $firstClock->sleep(Duration::seconds(2));
        $firstEventStore = $this->service(InMemoryEventStore::class);
        $firstQueue = $this->service(InMemoryQueue::class);
        $firstQueue->enqueue(
            new AsyncEnvelope(new \stdClass(), MessageContext::empty()),
            new AsyncEnqueueOptions(delay: Duration::seconds(5)),
        );
        $this->appendTransactionalEvent('before reboot');

        $this->reboot();
        self::assertSame($storage, $this->service(InMemoryStorage::class));
        self::assertNotSame($firstEventStore, $this->service(InMemoryEventStore::class));
        $queue = $this->service(InMemoryQueue::class);
        self::assertNotSame($firstQueue, $queue);
        $clock = $this->service(ClockInterface::class);
        self::assertNotSame($firstClock, $clock);
        self::assertInstanceOf(StatickClock::class, $clock);
        self::assertNull($queue->reserve());

        $clock->sleep(Duration::seconds(8));
        self::assertNotNull($queue->reserve());
        $this->appendTransactionalEvent('after reboot');
        $events = $this->service(EventStore::class)->load(StreamQuery::all())->events;
        self::assertCount(2, $events);
        self::assertSame('2026-09-01T09:00:02Z', (string) $events[0]->occurredAt);
        self::assertSame('2026-09-01T09:00:08Z', (string) $events[1]->occurredAt);
    }

    public function test_projections_inherit_the_test_default_and_can_explicitly_remain_asynchronous(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_synchronous_projections', $this->cacheDirectory);
        $this->kernel->boot();

        $store = $this->service(EventStore::class);
        $this->service(UnitOfWork::class)->run(function () use ($store): void {
            $store->append([
                new Event('testing.session.event', ['name' => 'inline'], ['course' => 'ddd']),
                $this->transactionalEvent('deferred'),
            ]);
            self::assertSame([], $this->projection()->applied);
        });

        self::assertSame(['inline'], $this->projection()->applied);
        self::assertSame([], $this->transactionalProjection()->readModel->applied);
        $this->service(ProjectionRefresh::class)->drain();
        self::assertSame(['inline'], $this->projection()->applied);
        self::assertSame(['deferred'], $this->transactionalProjection()->readModel->applied);
    }

    public function test_a_reboot_preserves_pending_projection_work_and_then_its_checkpoint(): void
    {
        $event = new Event('testing.session.event', ['name' => 'first'], ['course' => 'ddd']);
        $firstContainer = $this->kernel->getContainer();
        $this->service(UnitOfWork::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event]);
        });
        $this->reboot();
        self::assertNotSame($firstContainer, $this->kernel->getContainer());
        self::assertSame($firstContainer::class, $this->kernel->getContainer()::class);
        $previous = $this->service(EventStore::class)->load(StreamQuery::all());
        self::assertCount(1, $previous->events);
        self::assertSame(2, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(['first'], $this->projection()->applied);
        $this->reboot();
        self::assertSame(0, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame([], $this->projection()->applied);

        // Starting a new test session replaces the persistence while reusing the compiled kernel.
        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertSame(0, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(0, $this->service(QueueWorker::class)->drain());

        $next = new Event('testing.session.event', ['name' => 'second'], ['course' => 'ddd']);
        $this->service(UnitOfWork::class)->run(function () use ($next): void {
            $this->service(EventStore::class)->append([$next]);
        });
        $current = $this->service(EventStore::class)->load(StreamQuery::all(), from: $previous->checkpoint);
        self::assertSame([$next], $current->events);
    }

    #[TestWith([false], 'bundle default')]
    #[TestWith([true], 'explicit application service')]
    public function test_a_receipt_waits_for_projection_and_application_refreshes_across_reboots(bool $customCache): void
    {
        if ($customCache) {
            $this->kernel->shutdown();
            $this->kernel = new InMemorySessionKernel('test_custom_cache_refresh', $this->cacheDirectory);
            $this->kernel->boot();
        }

        $cache = $this->service(CacheRefresh::class);
        $tracking = $this->service(RefreshTracking::class);
        $projectionFamily = SessionProjection::NAME;
        $applicationFamily = 'application:summary';
        $workId = 'application:workspace';
        $cache->activate($workId, $applicationFamily, 'workspace');
        $receipt = $tracking->capture(function () use ($cache, $workId): void {
            $this->service(TransactionManager::class)->transactional(function () use ($cache, $workId): void {
                $this->service(UnitOfWork::class)->run(function (): void {
                    $this->service(EventStore::class)->append([
                        new Event('testing.session.event', ['name' => 'projected'], ['course' => 'ddd']),
                    ]);
                });
                $cache->invalidateInTransaction([['work' => $workId]]);
            });
        }, expect: [$projectionFamily, $applicationFamily])->receipt;
        self::assertNotNull($receipt);
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));

        $this->reboot();
        $tracking = $this->service(RefreshTracking::class);
        self::assertSame(2, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(['projected'], $this->projection()->applied);
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0, only: [$projectionFamily]));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));

        $work = $this->createMock(Traversal::class);
        $work
            ->expects(self::once())
            ->method('traverse')
            ->with(self::callback(
                static fn(TraversalContext $pass): bool => 'workspace' === $pass->key && null === $pass->cursor,
            ))
            ->willReturn(new TraversalResult(null, false));
        $workerCache = $this->service(InMemoryCacheRefresh::class);
        self::assertSame($this->service(CacheRefresh::class), $workerCache);
        self::assertTrue($workerCache->processOne([$applicationFamily => $work]));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
    }

    public function test_a_disabled_projection_stays_idle_across_kernel_reboots(): void
    {
        $projectionId = SessionProjection::NAME;
        $this->service(ProjectionRefresh::class)->activate($projectionId);
        InMemoryTestBundle::disableProjections($projectionId);
        $event = new Event('testing.session.event', ['name' => 'stored'], ['course' => 'ddd']);
        $this->service(UnitOfWork::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event, $this->transactionalEvent('enabled projection')]);
        });
        $this->reboot();
        self::assertSame(2, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(['enabled projection'], $this->transactionalProjection()->readModel->applied);
        self::assertSame([], $this->projection()->applied);
        self::assertCount(2, $this->service(EventStore::class)->load(StreamQuery::all())->events);
    }

    public function test_optional_storages_are_shared_by_the_kernels_in_one_session(): void
    {
        $key = new MappedKey(['id' => 'ddd']);
        $this->service(InMemoryRowDatabase::class)->seedRow('courses', 'id', $key->values);
        $this->service(UnitOfWork::class)->run(function (): void {
            $this->service(MediatorInterface::class)->send(new SessionNotification('ada'));
        });

        $this->reboot();
        self::assertSame($key->values, $this->service(InMemoryRowDatabase::class)->rowByKey('courses', $key));
        self::assertSame(0, $this->service(QueueWorker::class)->drain('default'));
        $notifier = $this->kernel->getContainer()->get(SessionNotifier::class);
        self::assertSame([], $notifier->recipients);
        self::assertSame(1, $this->service(QueueWorker::class)->drain('notifications'));
        self::assertSame(['ada'], $notifier->recipients);
        $this->reboot();
        self::assertSame(0, $this->service(QueueWorker::class)->drain('notifications'));

        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertFalse($this->service(InMemoryRowDatabase::class)->rowByKey('courses', $key));
    }

    public function test_unflushed_work_is_discarded_with_the_container(): void
    {
        $this->service(MediatorInterface::class)->send(new SessionNotification('pending'));
        self::assertSame(0, $this->service(QueueWorker::class)->drain('notifications'));
        $this->service(EventStore::class)->append([
            new Event('testing.session.event', ['name' => 'pending'], ['course' => 'ddd']),
        ]);

        $this->reboot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
    }

    public function test_a_failed_flush_restores_events_relations_refresh_requests_and_outbox_before_retry(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_rollback', $this->cacheDirectory);
        $this->kernel->boot();
        $store = $this->service(InMemoryEventStore::class);
        $store->append([$this->transactionalEvent('history')]);
        $rows = $this->service(InMemoryRowDatabase::class);
        $key = new MappedKey(['id' => 'ddd']);
        $rows->seedRow('courses', 'id', [...$key->values, 'name' => 'existing']);
        $model = $this->transactionalProjection()->readModel;
        $queue = $this->service(InMemoryQueue::class);
        $queue->enqueue(new AsyncEnvelope(new \stdClass(), MessageContext::empty()));

        $flush = function (?\RuntimeException $failure) use ($store, $rows, $key, $model, $queue): void {
            $this->service(UnitOfWork::class)->run(function () use (
                $failure,
                $store,
                $rows,
                $key,
                $model,
                $queue,
            ): void {
                $this->service(EventStore::class)->append([
                    $this->transactionalEvent('new'),
                    new Event('testing.session.event', ['name' => 'asynchronous'], ['course' => 'ddd']),
                ]);
                $this->service(AsyncMessageSender::class)->enqueue(
                    new AsyncEnvelope(new \stdClass(), MessageContext::empty()),
                );
                $check = $this->kernel->getContainer()->get(SessionFlushCheck::class);
                self::assertInstanceOf(SessionFlushCheck::class, $check);
                $check->schedule(function () use ($failure, $store, $rows, $key, $model, $queue): void {
                    self::assertTrue($rows->isTransactionActive());
                    $rows->seedRow('courses', 'id', [...$key->values, 'name' => 'new']);
                    self::assertCount(3, $store->load(StreamQuery::all())->events);
                    self::assertSame([], $model->applied);
                    self::assertSame(2, $queue->count());
                    if (null !== $failure) {
                        throw $failure;
                    }
                });
            });
        };

        $failure = new \RuntimeException('Late flush failure');
        try {
            $flush($failure);
            self::fail('The last flush participant must fail.');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
        }

        self::assertSame([['name' => 'history']], array_column($store->load(StreamQuery::all())->events, 'payload'));
        self::assertSame(['name' => 'existing'], $rows->rowByKey('courses', $key, ['name']));
        self::assertSame([], $model->applied);
        self::assertSame(0, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(1, $queue->count());

        $this->reboot();
        $flush(null);
        self::assertSame(['name' => 'new'], $rows->rowByKey('courses', $key, ['name']));
        self::assertFalse($rows->isTransactionActive());
        self::assertSame(4, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(['history', 'new'], $model->applied);
        self::assertSame(['asynchronous'], $this->projection()->applied);
    }

    public function test_a_caught_joined_failure_rolls_back_even_a_queue_first_opened_inside_the_transaction(): void
    {
        $storage = $this->service(InMemoryStorage::class);
        $transactions = $this->service(TransactionManager::class);
        $failure = new \RuntimeException('Joined transaction failed');

        try {
            $transactions->transactional(static function () use ($storage, $transactions, $failure): void {
                try {
                    $transactions->transactional(static function () use ($storage, $failure): void {
                        new InMemoryQueue(storage: $storage, name: 'late')->enqueue(
                            new AsyncEnvelope(new \stdClass(), MessageContext::empty()),
                        );
                        throw $failure;
                    }, TransactionMode::JoinOrStart);
                } catch (\RuntimeException $caught) {
                    self::assertSame($failure, $caught);
                }
            });
            self::fail('The joined failure must prevent the outer commit.');
        } catch (\RuntimeException $caught) {
            self::assertSame('The in-memory transaction was marked rollback-only.', $caught->getMessage());
        }

        self::assertSame(0, new InMemoryQueue(storage: $storage, name: 'late')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_sql_commit_failure_rolls_back_a_projection_and_the_in_memory_stores(bool $applicationOwnsTransaction): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise a failed SQL commit.');
        }

        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_postgres_rollback', $this->cacheDirectory);
        $this->kernel->boot();
        $connection = $this->kernel->getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('CREATE TEMP TABLE projection_names (name TEXT PRIMARY KEY)');
        $connection->executeStatement('CREATE TEMP TABLE projection_rows (
                name TEXT REFERENCES projection_names(name) DEFERRABLE INITIALLY DEFERRED
            )');
        $model = $this->transactionalProjection()->readModel;
        $append = function (): void {
            $this->service(UnitOfWork::class)->run(function (): void {
                $this->service(EventStore::class)->append([$this->transactionalEvent('new')]);
                $this->service(AsyncMessageSender::class)->enqueue(
                    new AsyncEnvelope(new \stdClass(), MessageContext::empty()),
                );
            });
        };
        $process = fn(): bool => $this->service(ProjectionRefresh::class)->processOne();
        $flushReturnedInsideTransaction = false;
        $write = function () use (
            $applicationOwnsTransaction,
            $append,
            $process,
            $connection,
            &$flushReturnedInsideTransaction,
        ): void {
            if (!$applicationOwnsTransaction) {
                $append();
                $process();

                return;
            }
            $this->service(TransactionManager::class)->transactional(static function () use (
                $append,
                $process,
                $connection,
                &$flushReturnedInsideTransaction,
            ): void {
                $append();
                self::assertTrue($process());
                $flushReturnedInsideTransaction = $connection->isTransactionActive();
            });
        };

        try {
            $write();
            self::fail('The deferred foreign key must fail at commit.');
        } catch (ForeignKeyConstraintViolationException) {
            self::assertSame($applicationOwnsTransaction, $flushReturnedInsideTransaction);
            self::assertFalse($connection->isTransactionActive());
            self::assertSame([], $connection->fetchFirstColumn('SELECT name FROM projection_rows'));
            $sourceWrites = $applicationOwnsTransaction ? 0 : 1;
            self::assertCount(
                $sourceWrites,
                $this->service(InMemoryEventStore::class)->load(StreamQuery::all())->events,
            );
            self::assertSame([], $model->applied);
            self::assertSame($sourceWrites, $this->service(InMemoryQueue::class)->count());
        }

        $connection->insert('projection_names', ['name' => 'new']);
        if ($applicationOwnsTransaction) {
            $write();
        } else {
            self::assertTrue($process());
        }
        self::assertTrue($process());
        self::assertFalse($process());
        self::assertSame(['new'], $connection->fetchFirstColumn('SELECT name FROM projection_rows'));
        self::assertSame(['new'], $model->applied);
        self::assertCount(1, $this->service(InMemoryEventStore::class)->load(StreamQuery::all())->events);
        self::assertSame(1, $this->service(InMemoryQueue::class)->count());
    }

    public function test_a_transaction_opened_directly_on_the_connection_cannot_commit_test_memory(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            self::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to exercise an externally owned transaction.');
        }

        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_postgres_rollback', $this->cacheDirectory);
        $this->kernel->boot();
        $connection = $this->kernel->getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();
        try {
            $this->expectExceptionMessage('Open transactions through the shared in-memory transaction manager');
            $this->service(TransactionManager::class)->transactional(static fn() => self::fail(
                'The decorated manager cannot finalize this transaction.',
            ), TransactionMode::JoinOrStart);
        } finally {
            self::assertTrue($connection->isTransactionActive());
            $connection->rollBack();
        }
    }

    public function test_an_application_can_replace_the_event_store_and_share_its_own_state(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_custom_store', $this->cacheDirectory);
        $this->kernel->boot();
        $event = new Event('testing.session.event', ['name' => 'custom'], ['course' => 'ddd']);
        $first = $this->kernel->getContainer()->get(SessionRecordingEventStore::class);
        self::assertInstanceOf(SessionRecordingEventStore::class, $first);
        $this->service(UnitOfWork::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event]);
        });
        self::assertSame(1, $first->appends);

        $this->reboot();
        $second = $this->kernel->getContainer()->get(SessionRecordingEventStore::class);
        self::assertNotSame($first, $second);
        $events = $this->service(EventStore::class)->load(StreamQuery::all())->events;
        self::assertCount(1, $events);
        self::assertSame($event->payload, $events[0]->payload);
        self::assertGreaterThan(0, $this->service(ProjectionRefresh::class)->drain());
        self::assertSame(['custom'], $this->projection()->applied);

        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
    }

    private function reboot(): void
    {
        $this->kernel->shutdown();
        $this->kernel->boot();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->kernel->getContainer()->get('test.' . $id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function projection(): SessionProjection
    {
        $projection = $this->kernel->getContainer()->get(SessionProjection::class);
        self::assertInstanceOf(SessionProjection::class, $projection);

        return $projection;
    }

    private function transactionalProjection(): SessionTransactionalProjection
    {
        $projection = $this->kernel->getContainer()->get(SessionTransactionalProjection::class);
        self::assertInstanceOf(SessionTransactionalProjection::class, $projection);

        return $projection;
    }

    private function appendTransactionalEvent(string $name): void
    {
        $this->service(UnitOfWork::class)->run(function () use ($name): void {
            $this->service(EventStore::class)->append([$this->transactionalEvent($name)]);
        });
    }

    private function transactionalEvent(string $name): Event
    {
        return new Event(
            'testing.session.transactional_event',
            ['name' => $name],
            ['course' => 'ddd'],
            occurredAt: $this->service(ClockInterface::class)->instant(),
        );
    }
}
