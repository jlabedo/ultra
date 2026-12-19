<?php

declare(strict_types=1);

namespace IamExample\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use IamExample\Administration;
use IamExample\Authorization;
use IamExample\Infrastructure\Rows\IamSchema;
use IamExample\Provisioning;
use IamExample\State\AuditEntry;
use IamExample\State\BindingState;
use IamExample\State\GroupState;
use IamExample\State\MembershipState;
use IamExample\State\PermissionState;
use IamExample\State\RoleState;
use IamExample\State\SubjectState;
use IamExample\State\TenantState;
use Ultra\Dbal_Doctrine\Connection as DoctrineConnection;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\QueryGuard;
use Ultra\MappedTable\QueryGuardDefinition;
use Ultra\MappedTable\QueryGuardDependency;
use Ultra\MappedTable\RowMapping;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Mapper_Compiler\NormalizationShapeAnalyzer;
use Ultra\StateStore\Attribute\StateId;
use Ultra\StateStore\StateMetadataFactory;
use Ultra\StateStore\StateMetadataRegistry;
use Ultra\StateStore\StateRowSets;
use Ultra\StateStore\StateStore;
use Ultra\Time\ClockInterface;
use Ultra\Transaction\DbalTransactionManager;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\UnitOfWork;

/** Composes StateStore views and MappedTable row sets on one connection. */
final readonly class Runtime
{
    public Administration $administration;
    public Authorization $authorization;
    public QueryGuard $authorizationGuard;
    public Provisioning $provisioning;
    public StateStore $states;
    public UnitOfWork $unitOfWork;

    public function __construct(Connection $connection, ClockInterface $clock, ?TransactionManager $transactions = null)
    {
        $classes = [
            TenantState::class,
            SubjectState::class,
            GroupState::class,
            RoleState::class,
            BindingState::class,
            MembershipState::class,
            AuditEntry::class,
        ];
        $shapes = [];
        $analyzer = new NormalizationShapeAnalyzer();
        foreach ([...$classes, PermissionState::class] as $class) {
            foreach (new \ReflectionClass($class)->getProperties() as $property) {
                if ([] === $property->getAttributes(StateId::class)) {
                    continue;
                }

                $shapes[$class] = $analyzer->forProperty($property);
            }
        }
        $metadataFactory = new StateMetadataFactory($shapes);
        $adapter = new PostgresMappedTableAdapter(new DoctrineConnection($connection));
        $metadata = [];
        foreach ($classes as $class) {
            $metadata[$class] = $metadataFactory->create($class)->toArray();
        }

        $rowSets = [];
        $schema = IamSchema::definition();
        foreach (RowMapping::tablesIn($schema) as $id => $table) {
            $rowSets[$id] = $adapter->compileRowSet($table, schema: $schema)();
        }
        $mappedTables = new MappedTableUnitOfWork(
            $rowSets,
            $adapter,
            queryGuards: [new QueryGuardDefinition('iam_authorization', [
                new QueryGuardDependency(IamSchema::SUBJECTS, 'tenant_id', ['active']),
                new QueryGuardDependency(IamSchema::GROUPS, 'tenant_id', ['active']),
                new QueryGuardDependency(IamSchema::MEMBERSHIPS, 'tenant_id', ['active']),
                new QueryGuardDependency(IamSchema::BINDINGS, 'tenant_id', ['active', 'expires_at']),
                new QueryGuardDependency(IamSchema::ROLES, 'tenant_id', ['active']),
                new QueryGuardDependency(IamSchema::ROLE_PERMISSIONS, 'tenant_id'),
            ])],
        );
        $normalizer = new UltraNormalizer(__DIR__ . '/../../var/normalizers');
        $this->states = new StateStore(
            new StateMetadataRegistry($metadata),
            new StateRowSets($rowSets, $mappedTables),
            $normalizer,
        );
        $this->authorizationGuard = $mappedTables->queryGuard('iam_authorization');
        $this->unitOfWork = new UnitOfWork(
            $mappedTables,
            $transactions ?? new DbalTransactionManager($connection, TransactionIsolationLevel::READ_COMMITTED),
        );
        $this->authorization = new Authorization($connection, $clock);
        $this->administration = new Administration(
            $this->states,
            $this->unitOfWork,
            $this->authorization,
            $this->authorizationGuard,
            $clock,
            $normalizer,
        );
        $this->provisioning = new Provisioning($this->states, $this->unitOfWork, $clock);
    }
}
