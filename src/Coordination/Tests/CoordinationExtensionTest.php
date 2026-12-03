<?php

declare(strict_types=1);

namespace Ultra\Coordination\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\Coordination\Attribute\MaterializedView;
use Ultra\Coordination\InMemory\InMemoryDirtyKeyTracker;
use Ultra\Coordination\InMemory\InMemoryRefreshPublication;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Maintenance\ReadModelMaintenance;
use Ultra\Coordination\Refresh\RefreshHandler;
use Ultra\Coordination\Refresh\RefreshStep;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\Coordination\Symfony\CoordinationExtension;
use Ultra\Coordination\TagNames;
use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;

/** @internal */
#[CoversNamespace('Ultra\Coordination\Symfony')]
final class CoordinationExtensionTest extends TestCase
{
    public function test_the_extension_discovers_private_views_and_registers_the_worker(): void
    {
        $builder = $this->builder();
        $builder->register('report.worker_template', RefreshWorker::class)->setAbstract(true);
        $this->registerWorker($builder, 'report.first_worker', 'report.worker_template');
        $this->registerWorker($builder, 'report.second_worker', 'report.worker_template');
        $builder->setAlias(RefreshWorker::class, 'report.first_worker');
        $builder->register('report.first', CompilerReportHandler::class)->setAutoconfigured(true);
        $builder->register('report.second', CompilerSecondReportHandler::class)->setAutoconfigured(true);
        $builder->compile();

        $first = $builder->get('report.first_worker.dirty');
        $second = $builder->get('report.second_worker.dirty');
        self::assertInstanceOf(DirtyKeyTracker::class, $first);
        self::assertInstanceOf(DirtyKeyTracker::class, $second);
        $first->bump('first', 'scope');
        $second->bump('second', 'scope');
        $commands = $builder->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $commands);
        $worker = new CommandTester($commands->get('ultra:read-model:run'));
        $worker->execute(['--once' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $worker->assertCommandIsSuccessful();
        self::assertStringContainsString('report: Progressed', $worker->getDisplay());
        self::assertStringContainsString('second_report: Progressed', $worker->getDisplay());
        self::assertSame([], $first->pending());
        self::assertSame([], $second->pending());
    }

    public function test_the_worker_is_not_registered_without_models(): void
    {
        $builder = $this->builder();
        $builder->compile();

        $commands = $builder->get('console.command_loader');
        self::assertInstanceOf(CommandLoaderInterface::class, $commands);
        self::assertFalse($commands->has('ultra:read-model:run'));
    }

    public function test_tagged_implementations_can_set_their_priority(): void
    {
        $builder = $this->builder();
        $builder->setParameter('background.model_id', 'ultra.projections');
        $builder->setParameter('urgent.priority', 10);
        $builder->register('background', CompilerReportMaintenance::class)->addTag(TagNames::MAINTENANCE, [
            'id' => '%background.model_id%',
            'priority' => -5,
        ]);
        $builder->register('normal', CompilerReportMaintenance::class)->addTag(TagNames::MAINTENANCE, [
            'id' => 'report',
        ]);
        $builder->register('urgent', CompilerReportMaintenance::class)->addTag(TagNames::MAINTENANCE, [
            'id' => 'urgent',
            'priority' => '%urgent.priority%',
        ]);
        $builder->setAlias('test.read_model_coordinator', ReadModelCoordinator::class)->setPublic(true);
        $builder->compile();

        $coordinator = $builder->get('test.read_model_coordinator');
        self::assertInstanceOf(ReadModelCoordinator::class, $coordinator);
        self::assertSame(['urgent', 'report', 'ultra.projections'], array_keys($coordinator->run('worker', 2)));
    }

    public function test_incompatible_materialized_view_classes_are_rejected_during_compilation(): void
    {
        $builder = $this->builder();
        $builder->register('bad.report', IncompatibleCompilerReport::class)->setAutoconfigured(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('Service "bad.report" must be a %s.', RefreshHandler::class));
        $builder->compile();
    }

    public function test_a_view_requires_its_refresh_worker(): void
    {
        $builder = $this->builder();
        $builder->register('report', CompilerReportHandler::class)->setAutoconfigured(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf('Read model maintenance requires service "%s"', RefreshWorker::class));
        $builder->compile();
    }

    public function test_materialized_views_cannot_share_a_worker_through_an_alias(): void
    {
        $builder = $this->builder();
        $this->registerWorker($builder, RefreshWorker::class);
        $builder->setAlias('report.second_worker', RefreshWorker::class);
        $builder->register('report.first', CompilerReportHandler::class)->setAutoconfigured(true);
        $builder->register('report.second', CompilerSecondReportHandler::class)->setAutoconfigured(true);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"report.first" and "report.second" must have separate refresh workers');
        $builder->compile();
    }

    public function test_a_workers_circular_service_inheritance_is_rejected(): void
    {
        $builder = $this->builder();
        $builder->setAlias(RefreshWorker::class, 'report.worker');
        $builder->setDefinition('report.worker', new ChildDefinition('report.worker_template'));
        $builder->setDefinition('report.worker_template', new ChildDefinition('report.worker'));
        $builder->register('report', CompilerReportHandler::class)->setAutoconfigured(true);

        $this->expectException(ServiceCircularReferenceException::class);
        $builder->compile();
    }

    #[TestWith(['report', 'report'])]
    #[TestWith(['ultra.projections', 'ultra.projections'])]
    #[TestWith(['report', '%report.model_id%'])]
    public function test_duplicate_ids_identify_both_services_during_compilation(string $id, string $firstId): void
    {
        $builder = $this->builder();
        $builder->setParameter('report.model_id', $id);
        $builder->register('first.report', CompilerReportMaintenance::class)->addTag(TagNames::MAINTENANCE, [
            'id' => $firstId,
        ]);
        $this->registerWorker($builder, RefreshWorker::class);
        $builder->register('second.report', CompilerReportHandler::class)->addTag(TagNames::MATERIALIZED_VIEW, [
            'id' => $id,
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf(
            'Read model maintenance ID "%s" is declared by both "first.report" and "second.report".',
            $id,
        ));
        $builder->compile();
    }

    /** @param array<string, mixed> $tag */
    #[TestWith([['id' => ''], 'must declare a non-empty ID usable as a string key'])]
    #[TestWith([['id' => '10'], 'must declare a non-empty ID usable as a string key'])]
    #[TestWith([['id' => 'report', 'priority' => '10'], 'must declare its priority as an integer'])]
    public function test_invalid_tag_options_are_rejected_during_compilation(array $tag, string $message): void
    {
        $builder = $this->builder();
        $builder->register('report', CompilerReportMaintenance::class)->addTag(TagNames::MAINTENANCE, $tag);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);
        $builder->compile();
    }

    private function builder(): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('report.second_worker_service', 'report.second_worker');
        new CoordinationExtension()->build($builder);
        $builder->addCompilerPass(new AddConsoleCommandPass(), PassConfig::TYPE_BEFORE_REMOVING);

        return $builder;
    }

    private function registerWorker(ContainerBuilder $builder, string $id, ?string $parent = null): void
    {
        $builder->register($id . '.dirty', InMemoryDirtyKeyTracker::class)->setPublic(true);
        $builder->register($id . '.revisions', InMemoryRefreshPublication::class);
        $worker = null === $parent
            ? $builder->register($id, RefreshWorker::class)
            : $builder->setDefinition($id, new ChildDefinition($parent));
        $worker->setArguments([
            new Reference($id . '.dirty'),
            new Reference($id . '.revisions'),
        ]);
    }
}

final class CompilerReportMaintenance implements ReadModelMaintenance
{
    public function run(string $workerId, ?int $maxSteps = null): MaintenanceResult
    {
        return MaintenanceResult::Progressed;
    }
}

#[MaterializedView('report')]
final class CompilerReportHandler implements RefreshHandler
{
    public function prepare(PendingKey $key): RefreshStep
    {
        if ('first' !== $key->channel) {
            throw new \LogicException('Unexpected channel for the first report.');
        }

        return new RefreshStep(static function (): void {}, $key->counter);
    }
}

#[MaterializedView('second_report', worker: '%report.second_worker_service%')]
final class CompilerSecondReportHandler implements RefreshHandler
{
    public function prepare(PendingKey $key): RefreshStep
    {
        if ('second' !== $key->channel) {
            throw new \LogicException('Unexpected channel for the second report.');
        }

        return new RefreshStep(static function (): void {}, $key->counter);
    }
}

#[MaterializedView('report')]
final class IncompatibleCompilerReport {}
