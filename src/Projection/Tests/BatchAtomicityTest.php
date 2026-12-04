<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use Ultra\EventStore\BucketHasher;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Sequence;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\ProjectionRunner;
use Ultra\Projection\ProjectionRuntime;
use Ultra\Projection\Tests\Support\CallbackEventStore;
use Ultra\Projection\Tests\Support\OwnedProjectionRows;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Testing\PostgresConnectionSupport;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\UnitOfWork\UnitOfWork;

require_once __DIR__ . '/Support/ProjectionModes.php';

/** @internal */
#[CoversNamespace('Ultra\\Projection')]
#[CoversNamespace('Ultra\\Projection_Postgres')]
final class BatchAtomicityTest extends ProjectionTestCase
{
    public function test_reentrant_batch_cannot_flush_or_clear_an_active_participant(): void
    {
        $rows = new OwnedProjectionRows();
        $projection = new PausingProjection($rows);
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer(), unitOfWork: [$rows]);
        $outer = new \Fiber(fn() => $runtime->applyBatch([]));
        $outer->start();

        try {
            $runtime->applyBatch([]);
            self::fail('Expected an overlapping projection batch to be rejected.');
        } catch (\LogicException $e) {
            self::assertStringContainsString('already has an active batch', $e->getMessage());
        }
        self::assertSame(['outer'], $rows->pending);
        self::assertSame(0, $rows->flushes);
        $outer->resume();
        self::assertSame(['outer'], $rows->stored);
        self::assertFalse($rows->hasPendingChanges());
    }

    #[TestWith(['apply'])]
    #[TestWith(['flush'])]
    public function test_failed_application_or_flush_leaves_model_and_checkpoint_retryable(string $stage): void
    {
        $fixture = $this->fixture('postgres');
        $projection = $fixture->durableProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $refresh = $fixture->refresh(new \Ultra\Projection\ProjectionCatalog($runtime));
        $refresh->activate($runtime->projectionId());
        $fixture->store->append([self::courseCreatedEvent('course', 'Math')]);
        $projection->failAt = $stage;
        try {
            $refresh->rebuild($runtime, 1, false);
            static::fail('Expected batch processing to fail.');
        } catch (\RuntimeException $exception) {
            static::assertSame('Failed ' . $stage . '.', $exception->getMessage());
        }
        static::assertSame([], array_column($projection->rows(), 'action'));
        static::assertNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));
        $projection->failAt = null;
        static::assertSame(1, $refresh->rebuild($runtime, 1, false));
        static::assertSame(['apply', 'flush'], array_column($projection->rows(), 'action'));
    }

    #[TestWith([null], 'expired after flush')]
    #[TestWith(['worker-2'], 'reassigned after observation')]
    #[TestWith(['worker-1'], 'reassigned to the same worker ID')]
    #[\PHPUnit\Framework\Attributes\Group('projection-legacy')]
    public function test_a_lost_claim_keeps_the_model_checkpoint_and_activity_retryable(?string $successor): void
    {
        self::markTestSkipped('CacheRefresh V1: legacy projection segments and coordinator are unsupported.');
        $clock = new StatickClock(new \DateTimeImmutable('2024-01-01T00:00:00Z'));
        $fixture = $this->fixture('postgres', $clock);
        $projection = $fixture->durableProjection();
        $normalizer = new UltraNormalizer();
        $runtime = new ProjectionRuntime($projection, $normalizer);
        $projectionId = $runtime->projectionId();
        $bucket = BucketHasher::bucketFor('course-1');
        $fixture->runner->ensureInitialized($runtime);
        $fixture->store->append([self::courseCreatedEvent('course-1', 'Math')]);
        $fixture->activity->bump($projectionId, $bucket);

        $eventStore = new CallbackEventStore($fixture->store, static function () use (
            $fixture,
            $projectionId,
            $bucket,
            $successor,
        ): void {
            $fixture->activity->bump($projectionId, $bucket);
            if (null !== $successor) {
                $segment = $fixture->segments->listSegments($projectionId)[0];
                $fixture->segments->releaseClaimedSegment($segment, 'worker-1');
                static::assertNotNull($fixture->segments->claimSegment($projectionId, 0, $successor));
            }
        });
        $afterFlush = $this->createStub(UnitOfWork::class);
        $afterFlush
            ->method('flush')
            ->willReturnCallback(static function () use ($clock, $successor): void {
                if (null === $successor) {
                    $clock->sleep(Duration::seconds(61));
                }
            });
        $interruptedRuntime = new ProjectionRuntime($projection, $normalizer, unitOfWork: [$afterFlush]);
        $runner = new ProjectionRunner($eventStore, $fixture->segments, $fixture->transactions, $fixture->activity);

        $result = $runner->runClaimedOnce($interruptedRuntime, $projectionId, 0, 'worker-1');

        static::assertFalse($result->claimedSegment);
        static::assertSame(0, $result->processedEvents);
        static::assertSame(0, $result->acknowledgedBuckets);
        static::assertSame([], array_column($projection->rows(), 'action'));
        $segment = $fixture->segments->listSegments($projectionId)[0];
        static::assertSame(Checkpoint::beginning()->serialize(), $segment->checkpoint->serialize());
        static::assertFalse($fixture->connection->isTransactionActive());
        $pending = $fixture->activity->pendingInSegment($projectionId, 0, 255);
        static::assertSame([2], array_column($pending, 'counter'));
        if (null !== $successor) {
            static::assertSame($successor, $segment->workerId);
        }

        $fixture->runner->recoverExpiredClaims($projectionId);
        $retry = $fixture->runner->runClaimedOnce($runtime, $projectionId, 0, $successor ?? 'worker-2');

        static::assertTrue($retry->claimedSegment);
        static::assertSame(1, $retry->processedEvents);
        static::assertSame(1, $retry->acknowledgedBuckets);
        static::assertSame(['apply', 'flush'], array_column($projection->rows(), 'action'));
        static::assertTrue($fixture->segments->listSegments($projectionId)[0]->checkpoint->contains(new Sequence(1)));
        static::assertSame([], $fixture->activity->pendingInSegment($projectionId, 0, 255));
    }

    #[TestWith(['apply'])]
    #[TestWith(['buffer'])]
    public function test_projection_owned_unit_of_work_flushes_atomically_and_clears_after_failure(string $stage): void
    {
        $fixture = $this->fixture('postgres');
        $projection = $fixture->bufferedProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $refresh = $fixture->refresh(new \Ultra\Projection\ProjectionCatalog($runtime));
        $refresh->activate($runtime->projectionId());
        $projection->failAt = $stage;
        $id = 'buffered-course';
        $fixture->store->append([self::courseCreatedEvent($id, 'Math')]);
        try {
            $refresh->rebuild($runtime, 1, false);
            static::fail('Expected batch failure.');
        } catch (\RuntimeException|\Doctrine\DBAL\Exception) {
            static::assertFalse($projection->hasPendingChanges());
            static::assertNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));
            foreach ([$projection->coursesTable, $projection->indexTable] as $table) {
                static::assertSame([], $fixture->connection->fetchAllAssociative('SELECT * FROM ' . $table));
            }
        }
        $projection->failAt = null;

        $result = $refresh->rebuild($runtime, 1, false);
        static::assertSame(1, $result);
        static::assertFalse($projection->hasPendingChanges());
        static::assertSame(
            [['id' => $id, 'name' => 'Math']],
            $fixture->connection->fetchAllAssociative('SELECT * FROM ' . $projection->coursesTable . ' ORDER BY id'),
        );
        static::assertSame(
            [['id' => $id, 'name' => 'Math']],
            $fixture->connection->fetchAllAssociative('SELECT * FROM ' . $projection->indexTable . ' ORDER BY id'),
        );
    }

    public function test_an_outer_transaction_owns_read_model_and_checkpoint_visibility(): void
    {
        $fixture = $this->fixture('postgres');
        $projection = $fixture->durableProjection();
        $runtime = new ProjectionRuntime($projection, new UltraNormalizer());
        $refresh = $fixture->refresh(new \Ultra\Projection\ProjectionCatalog($runtime));
        $refresh->activate($runtime->projectionId());
        $fixture->store->append([self::courseCreatedEvent('course', 'Math')]);
        $observer = PostgresConnectionSupport::connection(getenv('ULTRA_TEST_POSTGRES_DSN'));
        $observer->executeStatement('SET search_path TO ' . $fixture->prefix);
        $fixture->connection->beginTransaction();
        try {
            static::assertSame(1, $refresh->rebuild($runtime, 10, false));
            static::assertCount(2, $projection->rows());
            static::assertSame(0, (int) $observer->fetchOne('SELECT count(*) FROM ' . $projection->table));
            static::assertNull($observer->fetchOne('SELECT cursor FROM cache_refresh_work'));
        } finally {
            $fixture->connection->rollBack();
            $observer->close();
        }
        static::assertCount(0, $projection->rows());
        static::assertNull($fixture->connection->fetchOne('SELECT cursor FROM cache_refresh_work'));
    }
}

#[Projection(name: 'pausing', partitionBy: 'courseId')]
final readonly class PausingProjection
{
    public function __construct(
        private OwnedProjectionRows $rows,
    ) {}

    #[ProjectionFlush]
    public function flush(): void
    {
        $this->rows->pending[] = 'outer';
        \Fiber::suspend();
    }
}
