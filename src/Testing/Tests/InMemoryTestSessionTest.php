<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Refresh\RefreshPublication;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;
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
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\MessageHandling\RunProjectionSegment;
use Ultra\Projection\MessageHandling\WakeProjectionCoordinator;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionPhase;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionState;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\Testing\InMemory\WithInMemoryTestSession;
use Ultra\Testing\Tests\Support\InMemorySessionKernel;
use Ultra\Testing\Tests\Support\SessionFlushCheck;
use Ultra\Testing\Tests\Support\SessionNotification;
use Ultra\Testing\Tests\Support\SessionNotifier;
use Ultra\Testing\Tests\Support\SessionProjection;
use Ultra\Testing\Tests\Support\SessionRecordingEventStore;
use Ultra\Testing\Tests\Support\SessionSynchronousProjection;
use Ultra\Testing\Tests\Support\SessionSynchronousReadModel;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;
use Ultra\UnitOfWork\UnitOfWorkRunner;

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
        self::assertTrue($this->service(CoordinatorLease::class)->acquire(
            'clock-test',
            'worker',
            Duration::seconds(5),
        ));
        $this->appendSynchronousEvent('before reboot');

        $this->reboot();
        self::assertSame($storage, $this->service(InMemoryStorage::class));
        self::assertNotSame($firstEventStore, $this->service(InMemoryEventStore::class));
        $queue = $this->service(InMemoryQueue::class);
        self::assertNotSame($firstQueue, $queue);
        $clock = $this->service(ClockInterface::class);
        self::assertNotSame($firstClock, $clock);
        self::assertInstanceOf(StatickClock::class, $clock);
        self::assertNull($queue->reserve());
        self::assertTrue($this->service(CoordinatorLease::class)->hasLiveCoordinator('clock-test'));

        $clock->sleep(Duration::seconds(8));
        self::assertNotNull($queue->reserve());
        self::assertFalse($this->service(CoordinatorLease::class)->hasLiveCoordinator('clock-test'));
        $this->appendSynchronousEvent('after reboot');
        $events = $this->service(EventStore::class)->load(StreamQuery::all())->events;
        self::assertCount(2, $events);
        self::assertSame('2026-09-01T09:00:02+00:00', $events[0]->recordedAt?->format(DATE_ATOM));
        self::assertSame('2026-09-01T09:00:08+00:00', $events[1]->recordedAt?->format(DATE_ATOM));
    }

    public function test_a_reboot_preserves_pending_projection_work_and_then_its_checkpoint(): void
    {
        $event = new Event('testing.session.event', ['name' => 'first'], ['course' => 'ddd']);
        $firstContainer = $this->kernel->getContainer();
        $this->service(UnitOfWorkRunner::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event]);
        });
        $state = new ProjectionState('managed_projection', 3, ProjectionPhase::Live, 'fingerprint');
        $this->service(ProjectionStateRepository::class)->save($state);
        self::assertCount(1, $this->service(ProjectionActivity::class)->affected());
        self::assertNull($this->service(ProjectionStateRepository::class)->find(SessionSynchronousProjection::NAME));

        $this->reboot();
        self::assertNotSame($firstContainer, $this->kernel->getContainer());
        self::assertSame($firstContainer::class, $this->kernel->getContainer()::class);
        self::assertCount(1, $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertEquals($state, $this->service(ProjectionStateRepository::class)->find('managed_projection'));
        self::assertCount(1, $this->service(ProjectionActivity::class)->affected());
        self::assertGreaterThan(0, $this->service(QueueWorker::class)->drain());
        self::assertSame(['first'], $this->projection()->applied);
        self::assertSame([], $this->service(ProjectionActivity::class)->affected());
        $checkpoint = $this->service(ProjectionRunner::class)->listSegments('session_projection')[0]->checkpoint;

        $this->reboot();
        self::assertEquals(
            $checkpoint,
            $this->service(ProjectionRunner::class)->listSegments('session_projection')[0]->checkpoint,
        );
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
        self::assertSame([], $this->projection()->applied);

        // Starting a new test session replaces the persistence while reusing the compiled kernel.
        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertSame([], $this->service(ProjectionStateRepository::class)->all());
        self::assertSame([], $this->service(ProjectionRunner::class)->listSegments('session_projection'));
        self::assertSame([], $this->service(ProjectionActivity::class)->affected());
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
    }

    #[TestWith([false], 'before activation')]
    #[TestWith([true], 'with a live projection')]
    public function test_a_disabled_synchronous_projection_stays_idle_across_kernel_reboots(bool $live): void
    {
        $projectionId = SessionSynchronousProjection::NAME;
        $catalog = $this->service(ProjectionCatalog::class);
        $states = $this->service(ProjectionStateRepository::class);
        $previousState = null;
        if ($live) {
            $previousState = new ProjectionState(
                $projectionId,
                1,
                ProjectionPhase::Live,
                $catalog->definition($projectionId)->fingerprint,
            );
            $states->save($previousState);
        }
        InMemoryTestBundle::disableProjections($projectionId);
        $container = $this->kernel->getContainer();
        $this->appendSynchronousEvent('first');
        $this->reboot();
        self::assertSame($container::class, $this->kernel->getContainer()::class);
        $this->appendSynchronousEvent('second');

        self::assertEquals($previousState, $this->service(ProjectionStateRepository::class)->find($projectionId));
        self::assertSame([], $this->service(ProjectionRunner::class)->listSegments($projectionId));
        self::assertSame(
            ['first', 'second'],
            array_map(
                static fn(Event $event): mixed => $event->payload['name'],
                $this->service(EventStore::class)->load(StreamQuery::all())->events,
            ),
        );
        $readModel = new SessionSynchronousReadModel();
        self::assertSame($readModel, InMemoryTestBundle::storage()->getOrCreate(
            SessionSynchronousProjection::class,
            static fn() => $readModel,
        ));

        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertSame($container::class, $this->kernel->getContainer()::class);
        $this->appendSynchronousEvent('enabled in a new test');
        self::assertSame(['enabled in a new test'], $this->synchronousProjection()->readModel->applied);
    }

    public function test_a_disabled_asynchronous_projection_ignores_appends_and_queued_work(): void
    {
        $projectionId = SessionProjection::NAME;
        InMemoryTestBundle::disableProjections($projectionId);
        $event = new Event('testing.session.event', ['name' => 'stored'], ['course' => 'ddd']);
        $this->service(UnitOfWorkRunner::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event, self::synchronousEvent('enabled projection')]);
        });
        $activity = $this->service(ProjectionActivity::class);
        self::assertSame([], $activity->tracker->pendingForChannel($projectionId));
        self::assertSame(0, $this->service(InMemoryQueue::class)->count());
        self::assertSame(['enabled projection'], $this->synchronousProjection()->readModel->applied);

        $activity->bump($projectionId, 0);
        $mediator = $this->service(MediatorInterface::class);
        $this->service(UnitOfWorkRunner::class)->run(static function () use ($mediator, $projectionId): void {
            $mediator->send(new WakeProjectionCoordinator('coordinator'));
            $mediator->send(new RunProjectionSegment($projectionId, 0, 'worker'));
        });

        self::assertSame(2, $this->service(QueueWorker::class)->drain());
        self::assertSame([], $this->service(ProjectionRunner::class)->listSegments($projectionId));
        self::assertSame([], $this->projection()->applied);
        self::assertCount(2, $this->service(EventStore::class)->load(StreamQuery::all())->events);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_first_matching_append_activates_a_synchronous_projection(bool $hasHistory): void
    {
        if ($hasHistory) {
            $this->service(InMemoryEventStore::class)->append([self::synchronousEvent('history')]);
        }
        $readModel = $this->synchronousProjection()->readModel;
        self::assertSame(0, $readModel->initializations);

        $this->service(UnitOfWorkRunner::class)->run(function () use ($readModel): void {
            $this->service(EventStore::class)->append([self::synchronousEvent('first')]);
            self::assertSame([], $readModel->applied);
        });

        $expected = $hasHistory ? ['history', 'first'] : ['first'];
        self::assertSame($expected, $readModel->applied);
        self::assertSame(1, $readModel->initializations);
        $state = $this->service(ProjectionStateRepository::class)->find(SessionSynchronousProjection::NAME);
        self::assertSame(ProjectionPhase::Live, $state?->phase);
        self::assertSame(0, $this->service(QueueWorker::class)->drain());

        $this->reboot();
        $this->appendSynchronousEvent('second');
        self::assertSame([...$expected, 'second'], $this->synchronousProjection()->readModel->applied);
        self::assertSame(1, $this->synchronousProjection()->readModel->initializations);
    }

    public function test_the_test_profile_can_leave_activation_to_the_scenario(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_manual_activation', $this->cacheDirectory);
        $this->kernel->boot();
        $this->appendSynchronousEvent('history');
        $readModel = $this->synchronousProjection()->readModel;
        self::assertSame([], $readModel->applied);
        self::assertNull($this->service(ProjectionStateRepository::class)->find(SessionSynchronousProjection::NAME));

        $runtime = $this->service(ProjectionCatalog::class)->runtime(SessionSynchronousProjection::NAME);
        self::assertSame(1, $this->service(ProjectionRebuilder::class)->activate($runtime));
        $this->appendSynchronousEvent('live');
        self::assertSame(['history', 'live'], $readModel->applied);
    }

    public function test_optional_storages_are_shared_by_the_kernels_in_one_session(): void
    {
        $this->service(DirtyKeyTracker::class)->bump('analytics', 'course');
        self::assertTrue($this->service(CoordinatorLease::class)->acquire('analytics', 'first-worker'));
        $key = new MappedKey(['id' => 'ddd']);
        $this->service(InMemoryRowDatabase::class)->seedRow('courses', 'id', $key->values);
        $this->service(MediatorInterface::class)->send(new SessionNotification('ada'));

        $this->reboot();
        self::assertFalse($this->service(CoordinatorLease::class)->acquire('analytics', 'second-worker'));
        self::assertSame($key->values, $this->service(InMemoryRowDatabase::class)->rowByKey('courses', $key));
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
        $notifier = $this->kernel->getContainer()->get(SessionNotifier::class);
        self::assertSame([], $notifier->recipients);
        self::assertSame(1, $this->drainNamedQueue());
        self::assertSame(['ada'], $notifier->recipients);
        $worker = new RefreshWorker($this->service(DirtyKeyTracker::class), $this->service(RefreshPublication::class));
        self::assertSame(
            1,
            $worker->run(
                'analytics',
                static fn(PendingKey $key) => new RefreshStep(static function (): void {}, $key->counter),
            )->publishedSteps,
        );

        $this->reboot();
        self::assertSame([], $this->service(DirtyKeyTracker::class)->pending());
        self::assertSame(1, $this->service(RefreshPublication::class)->revision('analytics'));
        self::assertSame(0, $this->drainNamedQueue());

        $this->kernel->shutdown();
        InMemoryTestBundle::startStorage();
        $this->kernel->boot();
        self::assertTrue($this->service(CoordinatorLease::class)->acquire('analytics', 'another-worker'));
        self::assertFalse($this->service(InMemoryRowDatabase::class)->rowByKey('courses', $key));
        self::assertSame(0, $this->service(RefreshPublication::class)->revision('analytics'));
    }

    public function test_unflushed_work_is_discarded_with_the_container(): void
    {
        $this->service(EventStore::class)->append([
            new Event('testing.session.event', ['name' => 'pending'], ['course' => 'ddd']),
        ]);

        $this->reboot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
    }

    public function test_a_failed_flush_restores_events_relations_projections_and_outbox_before_retry(): void
    {
        $this->kernel->shutdown();
        $this->kernel = new InMemorySessionKernel('test_rollback', $this->cacheDirectory);
        $this->kernel->boot();
        $store = $this->service(InMemoryEventStore::class);
        $store->append([self::synchronousEvent('history')]);
        $rows = $this->service(InMemoryRowDatabase::class);
        $key = new MappedKey(['id' => 'ddd']);
        $rows->seedRow('courses', 'id', [...$key->values, 'name' => 'existing']);
        $model = $this->synchronousProjection()->readModel;
        $queue = $this->service(InMemoryQueue::class);
        $queue->enqueue(new AsyncEnvelope(new \stdClass(), MessageContext::empty()));

        $flush = function (?\RuntimeException $failure) use ($store, $rows, $key, $model, $queue): void {
            $this->service(UnitOfWorkRunner::class)->run(function () use (
                $failure,
                $store,
                $rows,
                $key,
                $model,
                $queue,
            ): void {
                $this->service(EventStore::class)->append([
                    self::synchronousEvent('new'),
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
                    self::assertSame(['history', 'new'], $model->applied);
                    self::assertSame(3, $queue->count());
                    self::assertCount(1, $this->service(ProjectionActivity::class)->affected());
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
        self::assertSame(0, $model->initializations);
        self::assertNull($this->service(ProjectionStateRepository::class)->find(SessionSynchronousProjection::NAME));
        self::assertSame([], $this->service(ProjectionRunner::class)->listSegments(SessionSynchronousProjection::NAME));
        self::assertSame([], $this->service(ProjectionActivity::class)->affected());
        self::assertSame(1, $queue->count());

        $this->reboot();
        $flush(null);
        self::assertSame(['name' => 'new'], $rows->rowByKey('courses', $key, ['name']));
        self::assertSame(1, $model->initializations);
        self::assertSame(
            ProjectionPhase::Live,
            $this->service(ProjectionStateRepository::class)->find(SessionSynchronousProjection::NAME)?->phase,
        );
        self::assertFalse($rows->isTransactionActive());
    }

    public function test_a_caught_projection_failure_rolls_back_even_a_queue_first_opened_inside_the_transaction(): void
    {
        $storage = $this->service(InMemoryStorage::class);
        $transactions = $this->service(TransactionManager::class);
        $failure = new \RuntimeException('Projection failed');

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
        $model = $this->synchronousProjection()->readModel;
        $append = function (): void {
            $this->service(UnitOfWorkRunner::class)->run(function (): void {
                $this->service(EventStore::class)->append([self::synchronousEvent('new')]);
                $this->service(AsyncMessageSender::class)->enqueue(
                    new AsyncEnvelope(new \stdClass(), MessageContext::empty()),
                );
            });
        };
        $flushReturnedInsideTransaction = false;
        $write = function () use (
            $applicationOwnsTransaction,
            $append,
            $connection,
            &$flushReturnedInsideTransaction,
        ): void {
            if (!$applicationOwnsTransaction) {
                $append();

                return;
            }
            $this->service(TransactionManager::class)->transactional(static function () use (
                $append,
                $connection,
                &$flushReturnedInsideTransaction,
            ): void {
                $append();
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
            self::assertSame([], $this->service(InMemoryEventStore::class)->load(StreamQuery::all())->events);
            self::assertSame([], $model->applied);
            self::assertNull($this->service(ProjectionStateRepository::class)->find(
                SessionSynchronousProjection::NAME,
            ));
            self::assertSame(0, $this->service(InMemoryQueue::class)->count());
        }

        $connection->insert('projection_names', ['name' => 'new']);
        $write();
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
        $this->service(UnitOfWorkRunner::class)->run(function () use ($event): void {
            $this->service(EventStore::class)->append([$event]);
        });
        self::assertSame(1, $first->appends);

        $this->reboot();
        $second = $this->kernel->getContainer()->get(SessionRecordingEventStore::class);
        self::assertNotSame($first, $second);
        $events = $this->service(EventStore::class)->load(StreamQuery::all())->events;
        self::assertCount(1, $events);
        self::assertSame($event->payload, $events[0]->payload);
        self::assertGreaterThan(0, $this->service(QueueWorker::class)->drain());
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

    private function drainNamedQueue(): int
    {
        $worker = $this->kernel->getContainer()->get('test.named_worker');
        self::assertInstanceOf(QueueWorker::class, $worker);

        return $worker->drain();
    }

    private function projection(): SessionProjection
    {
        $projection = $this->kernel->getContainer()->get(SessionProjection::class);
        self::assertInstanceOf(SessionProjection::class, $projection);

        return $projection;
    }

    private function synchronousProjection(): SessionSynchronousProjection
    {
        $projection = $this->kernel->getContainer()->get(SessionSynchronousProjection::class);
        self::assertInstanceOf(SessionSynchronousProjection::class, $projection);

        return $projection;
    }

    private function appendSynchronousEvent(string $name): void
    {
        $this->service(UnitOfWorkRunner::class)->run(function () use ($name): void {
            $this->service(EventStore::class)->append([self::synchronousEvent($name)]);
        });
    }

    private static function synchronousEvent(string $name): Event
    {
        return new Event('testing.session.synchronous_event', ['name' => $name], ['course' => 'ddd']);
    }
}
