<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests;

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
use Ultra\EventStore\StreamQuery;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedKey;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionPhase;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionState;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\Testing\InMemory\InMemoryTestSession;
use Ultra\Testing\InMemory\WithInMemoryTestSession;
use Ultra\Testing\Tests\Support\InMemorySessionKernel;
use Ultra\Testing\Tests\Support\SessionNotification;
use Ultra\Testing\Tests\Support\SessionNotifier;
use Ultra\Testing\Tests\Support\SessionProjection;
use Ultra\Testing\Tests\Support\SessionRecordingEventStore;
use Ultra\Testing\Tests\Support\SessionSynchronousProjection;
use Ultra\UnitOfWork\TransactionManager;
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
        InMemoryTestSession::start();
        $this->kernel->boot();
        self::assertSame([], $this->service(EventStore::class)->load(StreamQuery::all())->events);
        self::assertSame([], $this->service(ProjectionStateRepository::class)->all());
        self::assertSame([], $this->service(ProjectionRunner::class)->listSegments('session_projection'));
        self::assertSame([], $this->service(ProjectionActivity::class)->affected());
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_first_matching_append_activates_a_synchronous_projection(bool $hasHistory): void
    {
        if ($hasHistory) {
            InMemoryTestSession::current()
                ->eventStore()
                ->append([self::synchronousEvent('history')]);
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
        self::assertSame($this->service(InMemoryRowDatabase::class), $this->service(TransactionManager::class));
        self::assertFalse($this->service(CoordinatorLease::class)->acquire('analytics', 'second-worker'));
        self::assertSame($key->values, $this->service(InMemoryRowDatabase::class)->rowByKey('courses', $key));
        self::assertSame(0, $this->service(QueueWorker::class)->drain());
        $notifier = $this->kernel->getContainer()->get(SessionNotifier::class);
        self::assertSame([], $notifier->recipients);
        self::assertSame(1, $this->drainNamedQueue());
        self::assertSame(['ada'], $notifier->recipients);
        $worker = new RefreshWorker($this->service(DirtyKeyTracker::class), $this->service(RefreshPublication::class));
        self::assertSame(1, $worker->run(
            'analytics',
            static fn(PendingKey $key) => new RefreshStep(static function (): void {}, $key->counter),
        ));

        $this->reboot();
        self::assertSame([], $this->service(DirtyKeyTracker::class)->pending());
        self::assertSame(1, $this->service(RefreshPublication::class)->revision('analytics'));
        self::assertSame(0, $this->drainNamedQueue());

        $this->kernel->shutdown();
        InMemoryTestSession::start();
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
        InMemoryTestSession::start();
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
