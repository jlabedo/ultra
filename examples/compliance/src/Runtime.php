<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Refresh\SubjectBatchSize;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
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
    public QueueWorker $worker;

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
        $this->worker = $container->get(PostgresProjectionServices::CONSUMER);
    }
}
