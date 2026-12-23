<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Uid\Uuid;
use Ultra\CacheRefresh\Attribute\CacheFamily;
use Ultra\CacheRefresh\Attribute\RefreshOn;
use Ultra\CacheRefresh\Attribute\Route;
use Ultra\CacheRefresh\Invalidations;
use Ultra\CacheRefresh\RefreshTarget;
use Ultra\CacheRefresh\RefreshTracking;
use Ultra\CacheRefresh\RefreshWaitResult;
use Ultra\CacheRefresh\ScopeBatch;
use Ultra\CacheRefresh\ScopeResult;
use Ultra\CacheRefresh\Symfony\CacheFamilyCompilerPass;
use Ultra\CacheRefresh\TargetedRefresh;
use Ultra\CacheRefresh\Traversal;
use Ultra\CacheRefresh\TraversalContext;
use Ultra\CacheRefresh\TraversalResult;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\Container\ContainerExtension;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectionRefresh;
use Ultra\Projection\Tests\Support\BufferedProjectionRows;
use Ultra\Projection\Tests\Support\ProjectionTestCase;
use Ultra\Projection\Tests\Support\RunnerCourseCreated;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

require_once __DIR__ . '/Support/ProjectionFixtures.php';

final class CacheFamilyIntegrationTest extends ProjectionTestCase
{
    #[DataProvider('backends')]
    public function test_a_two_pass_backfill_loads_all_facts_before_refreshing_aggregates(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(CourseSource::class, CourseTotals::class, BufferedProjectionRows::class)
            ->withAlias('projection', BufferedProjectionRows::class)
            ->withAlias('totals', CourseTotals::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $rows = $container->get('projection');
        $totals = $container->get('totals');
        $count = (2 * ProjectionRefresh::DEFAULT_TRAVERSAL_BATCH_SIZE) + 2;
        $fixture->store->append(array_map(
            static fn(int $i) => self::courseCreatedEvent("C$i", "Course $i"),
            range(1, $count),
        ));
        $container->projectionRefresh()->activate('course_source');

        self::assertFalse($worker->processOne('totals'));
        self::assertTrue($worker->processOne('course_source'));
        self::assertSame(2, $worker->drain('course_source'));
        self::assertCount($count, $rows->stored);
        self::assertSame([], $totals->pages);
        self::assertSame(2, $worker->drain('totals'));
        self::assertSame([[], []], $totals->pages);
        self::assertSame([], $totals->batches);
        self::assertFalse($worker->processOne());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unknown refresh family: missing');
        $worker->drain('missing');
    }

    #[DataProvider('backends')]
    public function test_dependencies_keep_aggregates_queued_until_the_last_projection_page(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(CourseSource::class, DependentCourseTotals::class, BufferedProjectionRows::class)
            ->withAlias('projection', BufferedProjectionRows::class)
            ->withAlias('totals', DependentCourseTotals::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $rows = $container->get('projection');
        $totals = $container->get('totals');
        $count = (2 * ProjectionRefresh::DEFAULT_TRAVERSAL_BATCH_SIZE) + 2;
        $fixture->store->append(array_map(
            static fn(int $i) => self::courseCreatedEvent("C$i", "Course $i"),
            range(1, $count),
        ));
        $container->projectionRefresh()->activate('course_source');

        self::assertTrue($worker->processOne());
        self::assertFalse($worker->processOne('totals'));
        self::assertTrue($worker->processOne());
        self::assertFalse($worker->processOne('totals'));
        self::assertSame(3, $worker->drain());
        self::assertCount($count, $rows->stored);
        self::assertSame([$count, $count], $totals->factsPerPage);
        self::assertSame([], $totals->batches);
    }

    #[DataProvider('backends')]
    public function test_only_the_first_batch_waits_for_every_source_family_and_instance(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(RegionalReport::class, CourseTotals::class, DependentSearch::class)
            ->withAlias('search', DependentSearch::class)
            ->withAlias('work', UnitOfWork::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('tracking', RefreshTracking::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $search = $container->get('search');
        $tracking = $container->get('tracking');
        $emit = static fn(object $tag) => $container->get('work')->run(
            static fn() => $container->get('tags')->invalidate($tag),
        );

        $receipt = $tracking->capture(static fn() => $emit(new SummaryChanged('first')), expect: ['search'])->receipt;
        self::assertNotNull($receipt);
        self::assertSame(0, $worker->drain());
        $emit(new CourseChanged('01'));
        self::assertSame(2, $worker->drain('totals'));
        self::assertFalse($worker->processOne('search'));
        $emit(new RebuildReport());
        $emit(new RegionChanged('west'));
        self::assertSame(3, $worker->drain('totals'));
        self::assertTrue($worker->processOne('report'));
        self::assertFalse($worker->processOne('search'));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        self::assertSame(2, $worker->drain());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
        self::assertSame([['first']], $search->batches);

        $emit(new RegionChanged('east'));
        $emit(new SummaryChanged('later'));
        self::assertTrue($worker->processOne('search'));
        self::assertSame([['first'], ['later']], $search->batches);
    }

    public function test_unknown_backfill_dependencies_are_rejected_at_compilation(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('course_source');
        $this->projectionUltraLight()->withClass(DependentCourseTotals::class, BufferedProjectionRows::class)->boot();
    }

    public function test_a_synchronous_consumer_cannot_wait_for_a_worker_backfill(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Only asynchronous cache families');
        $this->projectionUltraLight()->withClass(SynchronousSearch::class, RegionalReport::class)->boot();
    }

    public function test_a_targeted_only_family_cannot_supply_a_backfill(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('implementing Traversal: search');
        $this->projectionUltraLight()->withClass(SearchReport::class, CourseSearch::class)->boot();
    }

    public function test_cycles_in_backfill_dependencies_are_rejected_without_emission_edges(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cyclic cache dependencies');
        $this->projectionUltraLight()->withClass(FirstReport::class, SecondReport::class)->boot();
    }

    #[DataProvider('backends')]
    public function test_a_projection_worker_refreshes_synchronous_children_and_records_the_others(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(CourseSource::class, CourseSummary::class, CourseSearch::class, BufferedProjectionRows::class)
            ->withAlias('projection', BufferedProjectionRows::class)
            ->withAlias('summary', CourseSummary::class)
            ->withAlias('search', CourseSearch::class)
            ->withAlias('work', UnitOfWork::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $rows = $container->get('projection');
        $summary = $container->get('summary');
        $search = $container->get('search');
        $container->get('work')->run(static fn() => $container
            ->eventStore()
            ->append([
                self::courseCreatedEvent('01', 'first'),
                self::courseCreatedEvent('01', 'second'),
            ]));
        self::assertSame([], $summary->batches);
        $before = $rows->flushes;
        self::assertTrue($worker->processOne());
        self::assertSame([['01']], $summary->batches);
        self::assertSame(['first', 'second', 'summary:01'], $rows->stored);
        self::assertSame([], $rows->pending);
        self::assertSame($before + 2, $rows->flushes);
        self::assertSame([], $search->batches);
        $worker->drain();
        self::assertSame([['01']], $summary->batches);
        self::assertSame([['01']], $search->batches);
    }

    #[DataProvider('backends')]
    public function test_initial_traversal_covers_early_receipts_and_defers_later_corrections(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(CourseTotals::class)
            ->withAlias('totals', CourseTotals::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('work', UnitOfWork::class)
            ->withAlias('tracking', RefreshTracking::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $totals = $container->get('totals');
        $tracking = $container->get('tracking');
        $invalidate = static fn(string $id) => $tracking->capture(static fn() => $container->get(
            'work',
        )->run(static fn() => $container->get('tags')->invalidate(
            new CourseChanged($id),
        )), expect: ['totals'])->receipt;

        $first = $invalidate('first');
        $second = $invalidate('second');
        self::assertSame([], $totals->batches);
        self::assertTrue($worker->processOne());
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($second, 0));
        $during = $invalidate('during');
        self::assertSame([], $totals->batches);
        self::assertTrue($worker->processOne());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($first, 0));
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($second, 0));
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($during, 0));
        self::assertSame(1, $worker->drain());
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($during, 0));
        $invalidate('after');
        self::assertSame(1, $worker->drain());
        self::assertSame([['during'], ['after']], $totals->batches);

        // A dynamic route fans out to both the ready instance and a new one.
        $container->get('work')->run(static fn() => $container->get('tags')->invalidate(new RegionChanged('west')));
        self::assertSame(3, $worker->drain());
        self::assertSame([['during'], ['after'], ['west']], $totals->batches);
        self::assertSame([[], [], ['west'], ['west']], $totals->pages);
    }

    #[DataProvider('backends')]
    public function test_composite_selectors_share_scope_progress_with_traversal(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(DailySales::class)
            ->withAlias('sales', DailySales::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('work', UnitOfWork::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $sales = $container->get('sales');
        $tags = $container->get('tags');
        $work = $container->get('work');
        $work->run(static function () use ($tags): void {
            $sale = new SaleChanged('01', 'north/é', 'a,"b', '02');
            // The lookup and declarative selector target the same composite scope.
            $tags->invalidate($sale, $sale, new ProductCorrection('01', 'north/é', 'a,"b', '02'));
            $sale->company = '1';
            $sale->day = '2';
            $tags->invalidate($sale);
        });
        self::assertSame(2, $worker->drain());
        $batches = $sales->batches;
        usort($batches, static fn(array $a, array $b): int => strcmp($a[0][0], $b[0][0]));
        self::assertSame(
            [
                [['01', 'north/é'], [['a,"b', '02']]],
                [['1', 'north/é'], [['a,"b', '2']]],
            ],
            $batches,
        );

        $work->run(static fn() => $tags->invalidate(new ShopChanged('01', 'north/é')));
        self::assertSame(1, $worker->drain());
        self::assertSame([[['01', 'north/é'], ['a,"b', '02'], 'applied']], $sales->passes);
    }

    #[DataProvider('backends')]
    public function test_repeated_uuid_instances_keep_distinct_composite_scopes(string $backend): void
    {
        $fixture = $this->fixture($backend);
        $postgres = null === $fixture->connection ? null : new PostgresProjectionImplementation($fixture->connection);
        $container = $this
            ->projectionUltraLight($fixture->store, $postgres)
            ->withExtension(new UnitOfWorkExtension())
            ->withService($fixture->transactions, TransactionManager::class)
            ->withClass(DailySales::class)
            ->withAlias('sales', DailySales::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('work', UnitOfWork::class)
            ->boot();
        $worker = $container->get(null === $postgres ? 'ultra.projection.refresh.consumer' : RefreshWorker::class);
        $company = Uuid::v4();
        $other = Uuid::v4();
        $product = Uuid::v4();
        $tags = $container->get('tags');
        $container->get('work')->run(static function () use ($tags, $company, $other, $product): void {
            $tags->invalidate(new CompanySale($company, 'sale', $product));
            $tags->invalidate(new CompanySale($other, 'sale', $product));
            $tags->invalidate(new CompanySale(Uuid::fromString((string) $company), 'return', $product));
            $tags->invalidate(new CompanySale($company, 'sale', $product));
        });
        self::assertSame(2, $worker->drain());
        $byCompany = [];
        foreach ($container->get('sales')->batches as [[$instance], $scopes]) {
            sort($scopes);
            $byCompany[$instance] = $scopes;
        }
        self::assertSame([['return', (string) $product], ['sale', (string) $product]], $byCompany[(string) $company]);
        self::assertSame([['sale', (string) $product]], $byCompany[(string) $other]);
    }

    public function test_omitting_scope_schedules_global_and_single_key_traversals(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new UnitOfWorkExtension())
            ->withClass(RegionalReport::class)
            ->withAlias('report', RegionalReport::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('work', UnitOfWork::class)
            ->boot();
        $container->get('work')->run(static fn() => $container->get('tags')->invalidate(
            new RebuildReport(),
            new RegionChanged('01'),
            new RegionChanged('01'),
        ));
        self::assertSame(2, $container->get('ultra.projection.refresh.consumer')->drain());
        $instances = $container->get('report')->instances;
        self::assertContains([], $instances);
        self::assertContains(['01'], $instances);
    }

    public function test_positional_selectors_cannot_turn_a_correction_into_a_traversal(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('named arguments for instanceBy and scopeBy');
        $this->projectionUltraLight()->withClass(PositionalSelector::class)->boot();
    }

    public function test_pending_selectors_release_tags_before_the_source_flush(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new UnitOfWorkExtension())
            ->withClass(CourseTotals::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('work', UnitOfWork::class)
            ->boot();
        $container->get('work')->run(static function () use ($container): void {
            $tag = new CourseChanged('01');
            $reference = \WeakReference::create($tag);
            $container->get('tags')->invalidate($tag);
            unset($tag);
            self::assertNull($reference->get());
        });
        self::assertSame(2, $container->get('ultra.projection.refresh.consumer')->drain('totals'));
    }

    public function test_empty_selectors_are_rejected_at_compilation(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('non-empty list of property names');
        $this->projectionUltraLight()->withClass(EmptySelector::class)->boot();
    }

    public function test_an_initial_traversal_requires_a_traversal_handler(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('asynchronous Traversal handler');
        $this->projectionUltraLight()->withClass(TargetedOnlyTotals::class)->boot();
    }

    public function test_tag_only_flush_captures_identifiers_and_a_new_worker_needs_no_original_tag_route(): void
    {
        $fixture = $this->fixture('postgres');
        $boot = fn(string $search) => $this
            ->projectionUltraLight($fixture->store, new PostgresProjectionImplementation($fixture->connection))
            ->withExtension(new UnitOfWorkExtension())
            ->withClass($search)
            ->withAlias('search', $search)
            ->withAlias('work', UnitOfWork::class)
            ->withAlias('tags', Invalidations::class)
            ->withAlias('tracking', RefreshTracking::class)
            ->boot();
        $first = $boot(CourseSearch::class);
        $tags = $first->get('tags');
        $work = $first->get('work');
        $tracking = $first->get('tracking');
        $receipt = $tracking->capture(static fn() => $work->run(static function () use ($tags): void {
            $input = new SummaryChanged('01');
            $tags->invalidate($input, new SummaryChanged('1'), new SummaryChanged('01'));
            $input->id = 'changed';
        }), expect: ['search'])->receipt;
        self::assertNotNull($receipt);
        self::assertSame(RefreshWaitResult::TimedOut, $tracking->await($receipt, 0));
        $second = $boot(RenamedSearch::class);
        self::assertSame(1, $second->get(RefreshWorker::class)->drain());
        $batches = $second->get('search')->batches;
        self::assertCount(1, $batches);
        sort($batches[0], SORT_STRING);
        self::assertSame(['01', '1'], $batches[0]);
        self::assertSame(RefreshWaitResult::Reached, $tracking->await($receipt, 0));
    }

    public function test_a_mode_override_executes_the_same_family_at_flush_and_abandoned_tags_are_cleared(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new UnitOfWorkExtension(), new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    $container->setParameter(CacheFamilyCompilerPass::MODES, ['search' => 'synchronous']);
                }
            })
            ->withClass(CourseSearch::class)
            ->withAlias('search', CourseSearch::class)
            ->withAlias('work', UnitOfWork::class)
            ->withAlias('tags', Invalidations::class)
            ->boot();
        $tags = $container->get('tags');
        $work = $container->get('work');
        $search = $container->get('search');
        $work->run(static function () use ($tags, $work): void {
            $tags->invalidate(new SummaryChanged('discard'));
            $work->markRollbackOnly();
        });
        $work->run(static function () use ($tags, $search): void {
            $tags->invalidate(new SummaryChanged('keep'));
            self::assertSame([], $search->batches);
        });
        self::assertSame([['keep']], $search->batches);
        self::assertSame(0, $container->get('ultra.projection.refresh.consumer')->drain());
    }

    public function test_an_undeclared_emission_cannot_create_an_async_loop(): void
    {
        $container = $this
            ->projectionUltraLight()
            ->withExtension(new UnitOfWorkExtension())
            ->withClass(UndeclaredProducer::class)
            ->withAlias('work', UnitOfWork::class)
            ->withAlias('tags', Invalidations::class)
            ->boot();
        $container->get('work')->run(static fn() => $container->get('tags')->invalidate(new CourseChanged('id')));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('did not declare emission');
        $container->get('ultra.projection.refresh.consumer')->processOne();
    }

    public function test_a_cycle_crossing_an_asynchronous_boundary_is_rejected_at_compilation(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cyclic cache dependencies');
        $this
            ->projectionUltraLight()
            ->withClass(CourseSummary::class, CyclicSearch::class, BufferedProjectionRows::class)
            ->boot();
    }
}

final readonly class CourseChanged
{
    public function __construct(
        public string $id,
    ) {}
}

final class SummaryChanged
{
    public function __construct(
        public string $id,
    ) {}
}

#[Projection('course_source', partitionBy: 'courseId')]
final readonly class CourseSource
{
    public function __construct(
        private Invalidations $tags,
        private BufferedProjectionRows $rows,
    ) {}

    #[ProjectionHandler]
    public function apply(RunnerCourseCreated $event): void
    {
        $this->rows->pending[] = $event->name;
        $this->tags->invalidate(new CourseChanged($event->courseId));
    }
}

#[CacheFamily('summary', synchronous: true, emits: [SummaryChanged::class])]
#[RefreshOn(CourseChanged::class, scopeBy: 'id')]
final class CourseSummary implements TargetedRefresh
{
    /** @var list<list<string>> */
    public array $batches = [];

    public function __construct(
        private readonly Invalidations $tags,
        private readonly BufferedProjectionRows $rows,
    ) {}

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->batches[] = $batch->identifiers();
        foreach ($batch->identifiers() as $id) {
            $this->rows->pending[] = 'summary:' . $id;
            $this->tags->invalidate(new SummaryChanged($id));
        }
        return new ScopeResult();
    }
}

#[CacheFamily('search')]
#[RefreshOn(SummaryChanged::class, scopeBy: 'id')]
class CourseSearch implements TargetedRefresh
{
    /** @var list<list<string>> */
    public array $batches = [];

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->batches[] = $batch->identifiers();
        return new ScopeResult();
    }
}

#[CacheFamily('search')]
#[RefreshOn(CourseChanged::class, scopeBy: 'id')]
final class RenamedSearch extends CourseSearch {}

#[CacheFamily('search', emits: [CourseChanged::class])]
#[RefreshOn(SummaryChanged::class, scopeBy: 'id')]
final class CyclicSearch extends CourseSearch {}

#[CacheFamily('undeclared')]
#[RefreshOn(CourseChanged::class, scopeBy: 'id')]
final readonly class UndeclaredProducer implements TargetedRefresh
{
    public function __construct(
        private Invalidations $tags,
    ) {}

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->tags->invalidate(new CourseChanged('id'));
        return new ScopeResult();
    }
}

#[CacheFamily('targeted_only', initialTraversal: true)]
final class TargetedOnlyTotals extends CourseSearch {}

final readonly class RegionChanged
{
    public function __construct(
        public string $region,
    ) {}
}

#[CacheFamily('totals', initialTraversal: true)]
#[RefreshOn(CourseChanged::class, scopeBy: 'id')]
final class CourseTotals extends CourseSearch implements Traversal
{
    /** @var list<list<string>> */
    public array $pages = [];

    /** @param list<RegionChanged> $tags
     * @return iterable<RefreshTarget>
     */
    #[Route(RegionChanged::class)]
    public function regions(array $tags): iterable
    {
        foreach ($tags as $tag) {
            yield RefreshTarget::scope([], $tag->region);
            yield RefreshTarget::scope([$tag->region], $tag->region);
        }
    }

    public function traverse(TraversalContext $pass): TraversalResult
    {
        $this->pages[] = $pass->instanceParts();
        return null === $pass->cursor ? new TraversalResult('page', true) : new TraversalResult(null, false);
    }
}

final class SaleChanged
{
    public function __construct(
        public string $company,
        public string $shop,
        public string $product,
        public string $day,
    ) {}
}

final readonly class ProductCorrection
{
    public function __construct(
        public string $company,
        public string $shop,
        public string $product,
        public string $day,
    ) {}
}

final readonly class ShopChanged
{
    public function __construct(
        public string $company,
        public string $shop,
    ) {}
}

final readonly class CompanySale
{
    public function __construct(
        public Uuid $company,
        public string $kind,
        public Uuid $product,
    ) {}
}

#[CacheFamily('sales')]
#[RefreshOn(CompanySale::class, instanceBy: 'company', scopeBy: ['kind', 'product'])]
#[RefreshOn(SaleChanged::class, instanceBy: ['company', 'shop'], scopeBy: ['product', 'day'])]
#[RefreshOn(ShopChanged::class, instanceBy: ['company', 'shop'])]
final class DailySales implements TargetedRefresh, Traversal
{
    /** @var list<array{list<string>, list<list<string>>}> */
    public array $batches = [];
    /** @var list<array{list<string>, list<string>, ?string}> */
    public array $passes = [];

    /** @param list<ProductCorrection> $tags
     * @return iterable<RefreshTarget>
     */
    #[Route(ProductCorrection::class)]
    public function corrections(array $tags): iterable
    {
        foreach ($tags as $tag) {
            yield RefreshTarget::scope([$tag->company, $tag->shop], [$tag->product, $tag->day]);
        }
    }

    public function refreshScopes(ScopeBatch $batch): ScopeResult
    {
        $this->batches[] = [$batch->instanceParts(), $batch->scopeParts()];
        return new ScopeResult([$batch->scopes[0]->withCursor('applied')]);
    }

    public function traverse(TraversalContext $pass): TraversalResult
    {
        [$entry] = $pass->lockScopes([['a,"b', '02']]);
        $this->passes[] = [$pass->instanceParts(), $entry->parts(), $entry->cursor];
        return new TraversalResult(null, false);
    }
}

#[CacheFamily('empty')]
#[RefreshOn(CourseChanged::class, scopeBy: [])]
final class EmptySelector extends CourseSearch {}

final readonly class RebuildReport {}

#[CacheFamily('report')]
#[RefreshOn(RebuildReport::class)]
#[RefreshOn(RegionChanged::class, instanceBy: 'region')]
class RegionalReport implements Traversal
{
    /** @var list<list<string>> */
    public array $instances = [];

    public function traverse(TraversalContext $pass): TraversalResult
    {
        $this->instances[] = $pass->instanceParts();
        return new TraversalResult(null, false);
    }
}

#[CacheFamily('positional')]
#[RefreshOn(CourseChanged::class, 'id')]
final class PositionalSelector extends CourseSearch implements Traversal
{
    public function traverse(TraversalContext $pass): TraversalResult
    {
        return new TraversalResult(null, false);
    }
}

#[CacheFamily('totals', initialTraversal: true, dependsOn: ['course_source'])]
#[RefreshOn(CourseChanged::class, scopeBy: 'id')]
final class DependentCourseTotals extends CourseSearch implements Traversal
{
    /** @var list<int> */
    public array $factsPerPage = [];

    public function __construct(
        private readonly BufferedProjectionRows $rows,
    ) {}

    public function traverse(TraversalContext $pass): TraversalResult
    {
        $this->factsPerPage[] = count($this->rows->stored);
        return null === $pass->cursor ? new TraversalResult('page', true) : new TraversalResult(null, false);
    }
}

#[CacheFamily('search', dependsOn: ['totals', 'report'])]
#[RefreshOn(SummaryChanged::class, scopeBy: 'id')]
final class DependentSearch extends CourseSearch {}

#[CacheFamily('first', dependsOn: ['second'])]
final class FirstReport extends RegionalReport {}

#[CacheFamily('second', dependsOn: ['first'])]
final class SecondReport extends RegionalReport {}

#[CacheFamily('sync', synchronous: true, dependsOn: ['report'])]
final class SynchronousSearch extends CourseSearch {}

#[CacheFamily('search_report', dependsOn: ['search'])]
final class SearchReport extends RegionalReport {}
