<?php

declare(strict_types=1);

namespace Ultra\Testing\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Ultra\CacheRefresh\CacheRefresh;
use Ultra\CacheRefresh\InMemoryCacheRefresh;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\Events\Attribute\Event;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\InMemory\InMemoryStorage;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\AsyncMessageSender;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\TagNames;
use Ultra\Messages\Attribute\Command;
use Ultra\Postgres\Future;
use Ultra\Postgres_Doctrine\TransactionManager as DoctrineTransactionManager;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\Testing\InMemory\InMemoryTestBundle;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Time\ClockInterface;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\TagNames as UnitOfWorkTags;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class InMemorySessionKernel extends AbstractKernel
{
    use KernelTrait;

    public const string CLOCK_START = '2026-09-01T09:00:00+00:00';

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

    public static function clock(): StatickClock
    {
        return new StatickClock(new \DateTimeImmutable(self::CLOCK_START));
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        if ('test_synchronous_projections' === $this->getEnvironment()) {
            $container->extension('ultra', ['projection' => ['default_mode' => 'synchronous']]);
        }
        $services = $container->services();
        $storage = service(InMemoryStorage::class);
        $services->set(ClockInterface::class, StatickClock::class)->factory([self::class, 'clock']);
        if ('test_custom_store' === $this->getEnvironment()) {
            $services->set(SessionRecordingEventStore::class)->autowire()->public();
            $services->alias(EventStore::class, SessionRecordingEventStore::class);
        }
        if ('test_rollback' === $this->getEnvironment()) {
            $services->alias(TransactionManager::class, InMemoryRowDatabase::class);
            $services->set(SessionFlushCheck::class)->tag(UnitOfWorkTags::UNIT_OF_WORK, ['priority' => -200])->public();
        }
        if ('test_postgres_rollback' === $this->getEnvironment()) {
            $services
                ->set(Connection::class)
                ->factory([PostgresConnectionSupport::class, 'connection'])
                ->args(['%env(ULTRA_TEST_POSTGRES_DSN)%'])
                ->public();
            $services->set(DoctrineTransactionManager::class)->args([service(Connection::class)]);
            $services->alias(TransactionManager::class, DoctrineTransactionManager::class);
        }

        if ('test_custom_cache_refresh' === $this->getEnvironment()) {
            $services->set(InMemoryCacheRefresh::class)->autowire();
            $services->alias(CacheRefresh::class, InMemoryCacheRefresh::class);
        }

        $services->set(SessionEvent::class)->autoconfigure();
        $services->set(SessionProjection::class)->autoconfigure()->public();
        $services->set(SessionTransactionalEvent::class)->autoconfigure();
        $transactional = $services
            ->set(SessionTransactionalProjection::class)
            ->args([$storage])
            ->autoconfigure()
            ->public();
        if ('test_postgres_rollback' === $this->getEnvironment()) {
            $transactional->arg('$connection', service(Connection::class));
        }
        $services->set(SessionNotifier::class)->autoconfigure()->public();
        $services->set('test.named_queue', InMemoryQueue::class)->autowire()->arg(
            '$name',
            'notifications',
        )->tag(TagNames::ASYNC_SENDER, ['channel' => 'notifications']);
        foreach ([
            ClockInterface::class,
            CacheRefresh::class,
            InMemoryCacheRefresh::class,
            RefreshTracking::class,
            EventStore::class,
            InMemoryEventStore::class,
            InMemoryQueue::class,
            InMemoryStorage::class,
            AsyncMessageSender::class,
            MediatorInterface::class,
            TransactionManager::class,
            UnitOfWork::class,
            QueueWorker::class,
            \Ultra\Projection\ProjectionRefresh::class,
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

#[Projection(name: self::NAME, partitionBy: 'course')]
final class SessionProjection
{
    public const string NAME = 'session_projection';

    /** @var list<string> */
    public array $applied = [];

    #[ProjectionHandler]
    public function apply(SessionEvent $event): void
    {
        $this->applied[] = $event->name;
    }
}

#[Event('testing.session.transactional_event')]
final readonly class SessionTransactionalEvent
{
    public function __construct(
        public string $name,
    ) {}
}

final class SessionTransactionalReadModel
{
    /** @var list<string> */
    public array $applied = [];

    /** @return \Closure(): void */
    public function snapshot(): \Closure
    {
        $applied = $this->applied;

        return function () use ($applied): void {
            $this->applied = $applied;
        };
    }
}

#[Projection(name: self::NAME, partitionBy: 'course', synchronous: false)]
final readonly class SessionTransactionalProjection
{
    public const string NAME = 'session_transactional_projection';

    public SessionTransactionalReadModel $readModel;

    public function __construct(
        InMemoryStorage $storage,
        private ?Connection $connection = null,
    ) {
        $this->readModel = $storage->getOrCreate(self::class, static function () use (
            $storage,
        ): SessionTransactionalReadModel {
            $model = new SessionTransactionalReadModel();
            $storage->transactions()->enlist($model->snapshot(...));

            return $model;
        });
    }

    #[ProjectionHandler]
    public function apply(SessionTransactionalEvent $event): void
    {
        $this->readModel->applied[] = $event->name;
        $this->connection?->insert('projection_rows', ['name' => $event->name]);
    }
}

#[Command]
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
    #[Asynchronous('session.notify', channel: 'notifications')]
    public function handle(SessionNotification $message): void
    {
        $this->recipients[] = $message->recipient;
    }
}

final class SessionRecordingEventStore implements EventStore
{
    use \Ultra\EventStore\LoadsStreamsIndividually;

    private readonly InMemoryEventStore $storage;

    public int $appends = 0;

    public function __construct(InMemoryStorage $storage)
    {
        $this->storage = new InMemoryEventStore($storage, name: self::class);
    }

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        return $this->storage->load($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        $this->storage->append($events, ...$appendConditions);
        ++$this->appends;
    }
}

final class SessionFlushCheck implements UnitOfWorkParticipant
{
    /** @var (\Closure(): void)|null */
    private ?\Closure $check = null;

    /** @param \Closure(): void $check */
    public function schedule(\Closure $check): void
    {
        $this->check = $check;
    }

    public function hasPendingChanges(): bool
    {
        return null !== $this->check;
    }

    public function flush(): void
    {
        $this->check?->__invoke();
    }

    public function clear(): void
    {
        $this->check = null;
    }
}
