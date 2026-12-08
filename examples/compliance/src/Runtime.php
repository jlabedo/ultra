<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Refresh\SubjectBatchSize;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Ultra\CacheRefresh_Postgres\RefreshWorker;
use Ultra\UnitOfWork\UnitOfWorkRunner;

/** Boots the application and exposes the entry points used by the demo and tests. */
final readonly class Runtime
{
    public Compliance $compliance;
    public ReferenceQueries $reference;
    public EligibilityQueries $queries;
    public UnitOfWorkRunner $work;
    public CommandLoaderInterface $commands;
    public RefreshWorker $worker;

    public function __construct(Connection $connection, int $subjectBatchSize = 100, string $environment = 'dev')
    {
        $kernel = new Kernel($environment, true);
        $kernel->boot();
        $container = $kernel->getContainer();
        $container->set(Connection::class, $connection);
        $container->set(SubjectBatchSize::class, new SubjectBatchSize($subjectBatchSize));
        $this->compliance = $container->get(Compliance::class);
        $this->reference = $container->get(ReferenceQueries::class);
        $this->queries = $container->get(EligibilityQueries::class);
        $this->work = $container->get(UnitOfWorkRunner::class);
        $this->commands = $container->get('console.command_loader');
        $this->worker = $container->get(RefreshWorker::class);
    }
}
