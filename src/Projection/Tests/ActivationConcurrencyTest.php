<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Group;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Coordination\ProjectionCoordinator;
use Ultra\Projection\ProjectingEventStore;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionMode;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\EarlierManagedModeProjection;
use Ultra\Projection\Tests\Support\ManagedBufferedModeProjection;
use Ultra\Projection\Tests\Support\PostgresProjectionTestCase;
use Ultra\Projection\Tests\Support\ProjectionModeFixture;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Testing\Concurrent\Cluster;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\SqlTrace;
use Ultra\Testing\SqlTraceMiddleware;

require_once __DIR__ . '/Support/ProjectionModes.php';

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class ActivationConcurrencyTest extends PostgresProjectionTestCase
{
    public function test_activation_excludes_an_uncommitted_writer_and_drains_its_late_event(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->refresh->activate($f->runtime->projectionId());
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-activation');
        [$peerStore, $peerRebuilder] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->store->append([self::courseCreatedEvent('c', 'late')]);
            $peer->executeStatement("SET lock_timeout = '20ms'");
            try {
                $peerRebuilder->activate($this->peerRuntime($f, $peer));
                static::fail('Activation must wait for the writer transaction.');
            } catch (DriverException $e) {
                static::assertSame('55P03', $e->getSQLState());
            }
            static::assertSame('building', $f->refresh->phase('mode_projection'));
            $connection->commit();
            $peer->executeStatement('RESET lock_timeout');
            static::assertSame(1, $peerRebuilder->activate($this->peerRuntime($f, $peer)));
            $peerStore->append([self::courseCreatedEvent('c', 'live')]);
            static::assertSame(['late', 'live'], $f->projection->names());
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    public function test_uncommitted_activation_blocks_appends_and_rollback_restores_building(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->refresh->activate($f->runtime->projectionId());
        $f->store->append([self::courseCreatedEvent('c', 'history')]);
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-blocked-writer');
        [$peerStore] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->rebuilder->activate($f->runtime);
            $peer->executeStatement("SET lock_timeout = '20ms'");
            try {
                $peerStore->append([self::courseCreatedEvent('c', 'blocked')]);
                static::fail('Writer must wait for activation commit.');
            } catch (DriverException $e) {
                static::assertSame('55P03', $e->getSQLState());
            }
            $connection->rollBack();
            $peer->executeStatement('RESET lock_timeout');
            static::assertSame('building', $f->refresh->phase('mode_projection'));
            static::assertSame([], $f->projection->names());
            $peerStore->append([self::courseCreatedEvent('c', 'after-rollback')]);
            static::assertSame([], $f->projection->names());
            static::assertSame(2, $f->rebuilder->activate($f->runtime));
            static::assertSame(['history', 'after-rollback'], $f->projection->names());
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    #[Group('slow')]
    #[Group('projection-concurrency')]
    public function test_append_waiting_on_its_second_projection_applies_the_event_after_activation_commits(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->refresh->activate($f->runtime->projectionId());
        $earlier = new ProjectionRuntime(new EarlierManagedModeProjection(), new UltraNormalizer());
        $f->catalog->add($earlier);
        $f->refresh->activate($earlier->projectionId());
        $connection = $f->fixture->connection;
        $activatorPid = (int) $connection->fetchOne('SELECT pg_backend_pid()');
        $dsn = $this->postgresDsn();
        $prefix = $f->fixture->prefix;
        $table = $f->projection->table;
        $worker = null;

        $connection->beginTransaction();
        try {
            $f->rebuilder->activate($f->runtime);
            $cluster = new Cluster(timeout: 5.0);
            $worker = $cluster->spawn(static function () use ($dsn, $prefix, $table): int {
                require_once __DIR__ . '/Support/ProjectionModes.php';
                $trace = new SqlTrace();
                $configuration = new Configuration();
                $configuration->setMiddlewares([new SqlTraceMiddleware($trace)]);
                $writer = PostgresConnectionSupport::connection($dsn, $configuration);
                try {
                    $normalizer = new UltraNormalizer();
                    [$store] = self::createActor(
                        $writer,
                        $prefix,
                        new ProjectionRuntime(new ManagedBufferedModeProjection($writer, $table), $normalizer),
                        new ProjectionRuntime(new EarlierManagedModeProjection(), $normalizer),
                    );
                    checkpoint('ready', (int) $writer->fetchOne('SELECT pg_backend_pid()'));
                    $store->append([self::courseCreatedEvent('c', 'after-activation')]);

                    return count(array_filter($trace->entries(), static fn($entry): bool => str_contains(
                        $entry->sql ?? '',
                        'FOR KEY SHARE',
                    )));
                } finally {
                    $writer->close();
                }
            });
            $writerPid = $worker->awaitCheckpoint('ready')->payload;
            $worker->release('ready');

            $deadline = microtime(true) + 5.0;
            do {
                $outcome = $worker->outcome();
                $blocked =
                    (int) $connection->fetchOne('SELECT count(*) FROM unnest(pg_blocking_pids(CAST(? AS INTEGER))) AS blocker(pid) WHERE pid = ?', [
                        $writerPid,
                        $activatorPid,
                    ]);
                if (1 === $blocked || null !== $outcome) {
                    break;
                }
                usleep(1_000);
            } while (microtime(true) < $deadline);
            static::assertSame(1, $blocked, 'The append must wait for activation. ' . $outcome?->exceptionMessage());
            $connection->commit();
            $outcome = $worker->join();
            static::assertTrue($outcome->isSuccess(), $outcome->exceptionMessage());
            static::assertSame(['after-activation'], $f->projection->names());
            static::assertGreaterThanOrEqual(1, $outcome->value());
        } finally {
            $worker?->stop();
            PostgresConnectionSupport::resetSharedConnection($connection);
        }
    }

    public function test_worker_application_holds_the_barrier_until_its_outer_transaction_ends(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->store->append([self::courseCreatedEvent('c', 'history')]);
        $f->refresh->activate($f->runtime->projectionId());
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-worker-barrier');
        [, $peerRebuilder] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->rebuilder->catchUp($f->runtime);
            $peer->executeStatement("SET lock_timeout = '20ms'");
            try {
                $peerRebuilder->activate($this->peerRuntime($f, $peer));
                static::fail('Activation must wait for the worker transaction.');
            } catch (DriverException $e) {
                static::assertSame('55P03', $e->getSQLState());
            }
            $connection->commit();
            $peer->executeStatement('RESET lock_timeout');
            static::assertSame(0, $peerRebuilder->activate($this->peerRuntime($f, $peer)));
            static::assertSame(['history'], $f->projection->names());
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    public function test_live_barriers_allow_independent_writers_to_remain_concurrent(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->rebuilder->activate($f->runtime);
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-concurrent-writer');
        [$peerStore] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->store->append([self::courseCreatedEvent('a', 'first')]);
            $peer->executeStatement("SET lock_timeout = '20ms'");
            $peerStore->append([self::courseCreatedEvent('b', 'second')]);
            $connection->commit();
            static::assertSame(['first', 'second'], $f->projection->names());
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    public function test_activation_recovers_a_lower_sequence_committed_after_a_catch_up_page(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $f->refresh->activate($f->runtime->projectionId());
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-gap-reader');
        $peer->executeStatement("SET lock_timeout = '100ms'");
        [$peerStore, $peerRebuilder] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->store->append([self::courseCreatedEvent('a', 'late-low-sequence')]);
            $peerStore->append([self::courseCreatedEvent('b', 'visible-high-sequence')]);
            static::assertSame(1, $peerRebuilder->catchUp($this->peerRuntime($f, $peer)));
            static::assertSame(['visible-high-sequence'], $f->projection->names());
            $connection->commit();
            static::assertSame(1, $f->rebuilder->activate($f->runtime));
            static::assertSame(['visible-high-sequence', 'late-low-sequence'], $f->projection->names());
            static::assertSame(0, $f->rebuilder->activate($f->runtime));
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    public function test_registration_proceeds_while_a_writer_without_synchronous_projections_is_open(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-old-writer');
        $implementation = new PostgresProjectionImplementation($peer, $f->fixture->prefix);
        [$oldStore] = self::createActor($peer, $f->fixture->prefix);
        $connection = $f->fixture->connection;
        $peer->beginTransaction();
        try {
            $oldStore->append([self::courseCreatedEvent('c', 'before-registration')]);
            $connection->executeStatement("SET lock_timeout = '20ms'");
            $f->refresh->activate($f->runtime->projectionId());
            static::assertSame('building', $f->refresh->phase('mode_projection'));
            $peer->commit();
            $connection->executeStatement('RESET lock_timeout');
            static::assertSame(1, $f->rebuilder->activate($f->runtime));
            $oldStore->append([self::courseCreatedEvent('c', 'after-registration')]);
            static::assertSame(['before-registration'], $f->projection->names());
            static::assertCount(2, $f->fixture->store->load(\Ultra\EventStore\StreamQuery::all())->events);
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $connection->executeStatement('RESET lock_timeout');
        }
    }

    public function test_activation_allows_appends_that_do_not_affect_the_projection(): void
    {
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Synchronous, true);
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-unrelated-writer');
        [$peerStore] = $this->actor($f, $peer);
        $connection = $f->fixture->connection;
        $connection->beginTransaction();
        try {
            $f->refresh->activate($f->runtime->projectionId());
            $f->rebuilder->activate($f->runtime);
            $connection->executeStatement('LOCK TABLE cache_refresh_work IN ACCESS EXCLUSIVE MODE');
            $peer->executeStatement("SET lock_timeout = '20ms'");
            $peerStore->append([new \Ultra\EventStore\Event('unrelated', [], ['otherId' => 'u'])]);
            static::assertSame([], $f->projection->names());
            $connection->commit();
            static::assertCount(1, $f->fixture->store->load(\Ultra\EventStore\StreamQuery::all())->events);
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $peer->executeStatement('RESET lock_timeout');
        }
    }

    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_async_coordination_processes_multiple_batches_while_managed_state_is_locked(): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $f = new ProjectionModeFixture($this->fixture('postgres'), ProjectionMode::Asynchronous, true);
        $f->store->append([self::courseCreatedEvent('c', 'first'), self::courseCreatedEvent('c', 'second')]);
        $coordinator = new ProjectionCoordinator(
            $f->catalog,
            $f->runner,
            $f->fixture->activity,
            $f->fixture->leases,
            $f->fixture->activator,
        );
        $connection = $f->fixture->connection;
        $peer = PostgresConnectionSupport::sharedConnection($this->postgresDsn(), 'projection-locked-managed-state');
        $peer->beginTransaction();
        try {
            $states = new PostgresProjectionImplementation($peer, $f->fixture->prefix)->createStateRepository();
            $states->lockRegistrationExclusive();
            $peer->executeStatement('LOCK TABLE cache_refresh_work IN ACCESS EXCLUSIVE MODE');
            $connection->executeStatement("SET lock_timeout = '20ms'");

            $result = $coordinator->run('async-worker', batchSize: 1, maxCycles: 1);

            static::assertSame(2, $result->processedEvents);
            static::assertSame(1, $result->acknowledgedBuckets);
            static::assertSame(['first', 'second'], $f->projection->names());
        } finally {
            PostgresConnectionSupport::resetSharedConnection($connection);
            PostgresConnectionSupport::resetSharedConnection($peer);
            $connection->executeStatement('RESET lock_timeout');
        }
    }

    private function peerRuntime(ProjectionModeFixture $f, Connection $connection): ProjectionRuntime
    {
        return new ProjectionRuntime(
            new ManagedBufferedModeProjection($connection, $f->projection->table),
            new UltraNormalizer(),
        );
    }

    /** @return array{ProjectingEventStore, ProjectionRebuilder} */
    private function actor(ProjectionModeFixture $f, Connection $connection): array
    {
        return self::createActor($connection, $f->fixture->prefix, $this->peerRuntime($f, $connection));
    }

    /** @return array{ProjectingEventStore, ProjectionRebuilder} */
    private static function createActor(Connection $connection, string $prefix, ProjectionRuntime ...$runtimes): array
    {
        $implementation = new PostgresProjectionImplementation($connection, $prefix);
        $store = PostgresTestSupport::storeForImplementation($connection, $prefix . 'event_', 'query-streams');
        $catalog = new ProjectionCatalog(...$runtimes);
        $connection->executeStatement('SET search_path TO ' . $prefix . ', public');
        $refresh = $implementation->createRefresh(
            $implementation->createRefreshQueue(new UltraNormalizer()),
            $store,
            $catalog,
        );
        return [new ProjectingEventStore($store, $refresh), new ProjectionRebuilder($refresh)];
    }
}
