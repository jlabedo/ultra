<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Refresh\EligibilityRefresh;
use ComplianceExample\Refresh\Scope;
use ComplianceExample\Refresh\SubjectBatchSize;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Ultra\Coordination\Maintenance\MaintenanceResult;
use Ultra\Coordination\Maintenance\ReadModelCoordinator;
use Ultra\Coordination\Refresh\RefreshWorker;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\Projection_Postgres\PostgresProjectionServices;
use Ultra\UnitOfWork\UnitOfWorkRunner;

/** Boots the application and exposes the entry points used by the demo and tests. */
final readonly class Runtime
{
    public Compliance $compliance;
    public ReferenceQueries $reference;
    public EligibilityQueries $queries;
    public UnitOfWorkRunner $work;
    public CommandLoaderInterface $commands;
    private QueueWorker $projector;
    private EligibilityRefresh $eligibility;
    private RefreshWorker $refreshWorker;
    private ReadModelCoordinator $readModels;

    public function __construct(Connection $connection, int $subjectBatchSize = 100)
    {
        $kernel = new Kernel('dev', true);
        $kernel->boot();
        $container = $kernel->getContainer();
        $container->set(Connection::class, $connection);
        $container->set(SubjectBatchSize::class, new SubjectBatchSize($subjectBatchSize));
        $this->compliance = $container->get(Compliance::class);
        $this->reference = $container->get(ReferenceQueries::class);
        $this->queries = $container->get(EligibilityQueries::class);
        $this->work = $container->get(UnitOfWorkRunner::class);
        $this->commands = $container->get('console.command_loader');
        $this->projector = $container->get(PostgresProjectionServices::CONSUMER);
        $this->eligibility = $container->get(EligibilityRefresh::class);
        $this->refreshWorker = $container->get(RefreshWorker::class);
        $this->readModels = $container->get(Kernel::READ_MODEL_COORDINATOR);
    }

    /** @return array<string, MaintenanceResult> */
    public function maintain(string $workerId, ?int $maxStepsPerModel = null): array
    {
        return $this->readModels->run($workerId, $maxStepsPerModel);
    }

    /** Drain available projection wakes and return the number of deliveries. */
    public function project(): int
    {
        return $this->projector->drain();
    }

    /** Publish at most this many subject replacements or qualification pages. */
    public function refresh(string $account, int $maxSteps = 100): int
    {
        return $this->refreshWorker->run(
            Scope::channel($account),
            $this->eligibility->prepare(...),
            $maxSteps,
        )->publishedSteps;
    }
}
