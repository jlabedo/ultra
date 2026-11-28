<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests\Support;

use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Ultra\Coordination\Lease\CoordinatorLease;
use Ultra\Coordination\Refresh\RefreshPublication;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\TagNames;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\Attribute\ProjectionInitializer;
use Ultra\Projection\Coordination\ProjectionActivity;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionMode;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\Testing\InMemory\InMemoryTestSession;
use Ultra\UnitOfWork\TransactionManager;
use Ultra\UnitOfWork\UnitOfWorkRunner;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class InMemorySessionKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(
        string $environment,
        private readonly string $cacheDirectory,
    ) {
        parent::__construct($environment, false);
    }

    public function getCacheDir(): string
    {
        return $this->cacheDirectory . '/' . $this->getEnvironment();
    }

    public function getBuildDir(): string
    {
        return $this->getCacheDir();
    }

    public function registerBundles(): iterable
    {
        yield new ServicesBundle();
        yield new UltraBundle();
        yield new InMemoryTestBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        if ('test_manual_activation' === $this->getEnvironment()) {
            $container->parameters()->set(InMemoryTestBundle::ACTIVATE_SYNCHRONOUS_PROJECTIONS, false);
        }
        $services = $container->services();
        $session = service(InMemoryTestSession::class);
        if ('test_custom_store' === $this->getEnvironment()) {
            $services->set(SessionRecordingEventStore::class)->args([$session])->public();
            $services->alias(EventStore::class, SessionRecordingEventStore::class);
        }

        $services->set(SessionEvent::class)->autoconfigure();
        $services->set(SessionProjection::class)->autoconfigure()->public();
        $services->set(SessionSynchronousEvent::class)->autoconfigure();
        $services->set(SessionSynchronousProjection::class)->args([$session])->autoconfigure()->public();
        $services->set(SessionNotifier::class)->autoconfigure()->public();
        $services
            ->set('test.named_queue', InMemoryQueue::class)
            ->factory([$session, 'queue'])
            ->args(['notifications'])
            ->tag(TagNames::ASYNC_SENDER, ['channel' => 'notifications']);
        $services
            ->set('test.named_worker', QueueWorker::class)
            ->args([service('test.named_queue'), service('service_container')])
            ->public();
        $services->alias(TransactionManager::class, InMemoryRowDatabase::class);
        foreach ([
            EventStore::class,
            MediatorInterface::class,
            TransactionManager::class,
            UnitOfWorkRunner::class,
            QueueWorker::class,
            ProjectionCatalog::class,
            ProjectionRebuilder::class,
            ProjectionRunner::class,
            ProjectionStateRepository::class,
            ProjectionActivity::class,
            DirtyKeyTracker::class,
            CoordinatorLease::class,
            RefreshPublication::class,
            InMemoryRowDatabase::class,
        ] as $id) {
            $services->alias('test.' . $id, $id)->public();
        }
    }
}

#[Event('testing.session.event')]
final readonly class SessionEvent
{
    public function __construct(
        public string $name,
    ) {}
}

#[Projection(name: 'session_projection', partitionBy: 'course')]
final class SessionProjection
{
    /** @var list<string> */
    public array $applied = [];

    #[ProjectionHandler]
    public function apply(SessionEvent $event): void
    {
        $this->applied[] = $event->name;
    }
}

#[Event('testing.session.synchronous_event')]
final readonly class SessionSynchronousEvent
{
    public function __construct(
        public string $name,
    ) {}
}

final class SessionSynchronousReadModel
{
    public int $initializations = 0;

    /** @var list<string> */
    public array $applied = [];
}

#[Projection(name: self::NAME, partitionBy: 'course', mode: ProjectionMode::Synchronous)]
final readonly class SessionSynchronousProjection
{
    public const string NAME = 'session_synchronous_projection';

    public SessionSynchronousReadModel $readModel;

    public function __construct(InMemoryTestSession $session)
    {
        $this->readModel = $session->getOrCreate(self::class, static fn() => new SessionSynchronousReadModel());
    }

    #[ProjectionInitializer]
    public function initialize(): void
    {
        ++$this->readModel->initializations;
    }

    #[ProjectionHandler]
    public function apply(SessionSynchronousEvent $event): void
    {
        $this->readModel->applied[] = $event->name;
    }
}

final readonly class SessionNotification
{
    public function __construct(
        public string $recipient,
    ) {}
}

final class SessionNotifier
{
    /** @var list<string> */
    public array $recipients = [];

    #[Handles]
    #[Asynchronous('notifications')]
    public function handle(SessionNotification $message): void
    {
        $this->recipients[] = $message->recipient;
    }
}

final class SessionRecordingEventStore implements EventStore
{
    private readonly InMemoryEventStore $storage;

    public int $appends = 0;

    public function __construct(InMemoryTestSession $session)
    {
        $this->storage = $session->getOrCreate(self::class, static fn() => new InMemoryEventStore());
    }

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        return $this->storage->load($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        $this->storage->append($events, ...$appendConditions);
        ++$this->appends;
    }
}
