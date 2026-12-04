<?php

declare(strict_types=1);

namespace ComplianceExample;

use ComplianceExample\Event\EvidenceProvided;
use ComplianceExample\Event\EvidenceWithdrawn;
use ComplianceExample\Event\QualificationDefined;
use ComplianceExample\Refresh\EligibilityRefresh;
use ComplianceExample\Refresh\SubjectBatchSize;
use ComplianceExample\State\EvidenceState;
use ComplianceExample\State\QualificationState;
use ComplianceExample\Write\DefineQualification;
use ComplianceExample\Write\ProvideEvidence;
use ComplianceExample\Write\WithdrawEvidence;
use Doctrine\DBAL\Connection;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Ultra\EventStore\EventStore;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\Projection\Bundle\ProjectionImplementationInterface;
use Ultra\Projection\Bundle\TagNames;
use Ultra\Projection_Postgres\PostgresProjectionImplementation;
use Ultra\Projection_Postgres\PostgresProjectionServices;
use Ultra\SymfonyBundle\UltraBundle;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\DbalTransactionManager;
use Ultra\UnitOfWork\TransactionalUnitOfWorkRunner;
use Ultra\UnitOfWork\UnitOfWorkRunner;

final class Kernel extends BaseKernel
{
    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        // Generated services include absolute dependency paths. Isolate the two Composer installations.
        $kernelFile = new \ReflectionClass(BaseKernel::class)->getFileName();

        return parent::getCacheDir() . '/' . substr(hash('sha256', (string) $kernelFile), 0, 12);
    }

    public function registerBundles(): iterable
    {
        yield new UltraBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register(Connection::class)->setSynthetic(true)->setPublic(true);
            $container->register(SubjectBatchSize::class)->setSynthetic(true)->setPublic(true);

            foreach ([
                EventStore::class => PostgresEventStoreQueryStreams::class,
                TransactionManager::class => DbalTransactionManager::class,
                ProjectionImplementationInterface::class => PostgresProjectionImplementation::class,
                MappedTableAdapter::class => PostgresMappedTableAdapter::class,
            ] as $id => $class) {
                $container->register($id, $class)->setAutowired(true);
            }
            foreach ([
                DefineQualification::class,
                ProvideEvidence::class,
                WithdrawEvidence::class,
                EvidenceProvided::class,
                EvidenceWithdrawn::class,
                QualificationDefined::class,
                EvidenceState::class,
                QualificationState::class,
                ComplianceSchema::class,
                SourceProjection::class,
            ] as $class) {
                $container
                    ->register($class)
                    ->setAutoconfigured(true)
                    ->setAutowired(SourceProjection::class === $class);
            }
            $container->getDefinition(SourceProjection::class)->addTag(TagNames::PERSISTENCE, [
                'service' => 'compliance.sources.persistence',
            ]);
            $container
                ->register(EligibilityRefresh::class)
                ->setAutowired(true)
                ->addTag('ultra.cache_refresh.work', ['family' => ComplianceSchema::ELIGIBILITY]);
            foreach ([
                Compliance::class,
                EligibilityQueries::class,
                ReferenceQueries::class,
            ] as $class) {
                $container->register($class)->setAutowired(true)->setPublic(true);
            }
            $container->setAlias(UnitOfWorkRunner::class, TransactionalUnitOfWorkRunner::class)->setPublic(true);
            $container
                ->register(RefreshCommand::class)
                ->setArgument('$worker', new Reference(PostgresProjectionServices::CONSUMER))
                ->addTag('console.command');
            $container->register(SetupCommand::class)->setAutowired(true)->addTag('console.command');
            $container->addCompilerPass(new AddConsoleCommandPass());
        });
    }
}
