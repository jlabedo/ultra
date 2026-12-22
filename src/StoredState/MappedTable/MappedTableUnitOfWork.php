<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Psr\Container\ContainerInterface;
use Ultra\MappedTable\Guard\QueryGuardRules;
use Ultra\MappedTable\Guard\QueryGuardWork;
use Ultra\MappedTable\Plan\RowMembershipPlan;
use Ultra\MappedTable\Plan\RowSetDependencies;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

/**
 * Coordinates the defined row sets that persist in one transaction.
 *
 * @phpstan-import-type Schedule from RowSetDependencies
 */
final class MappedTableUnitOfWork implements UnitOfWorkParticipant
{
    /** @var array<string, BatchedRowSet|OptimisticRowSet> */
    private array $rowSets = [];

    /** @var Schedule */
    private readonly array $schedule;

    private readonly QueryGuardWork $guards;

    /**
     * @param array<string, BatchedRowSet|OptimisticRowSet> $rowSets Keyed by row set ID when used with declared dependencies or guards.
     * @param Schedule|null $compiledSchedule Supplied by the container compiler.
     * @param list<QueryGuardDefinition>|QueryGuardRules $queryGuards
     */
    public function __construct(
        array $rowSets,
        private readonly MappedTableAdapter $adapter,
        ?array $compiledSchedule = null,
        array|QueryGuardRules $queryGuards = [],
        ?ContainerInterface $guardRows = null,
    ) {
        $mappings = [];
        foreach ($rowSets as $definition => $rowSet) {
            $rowSet->assertCanEnroll($adapter);
            $mappings[$definition] = $rowSet->mappingForCoordination();
        }

        $this->schedule = $compiledSchedule ?? RowSetDependencies::compile($mappings);
        $rules = $queryGuards instanceof QueryGuardRules
            ? $queryGuards
            : QueryGuardRules::compile($queryGuards, $mappings);
        foreach ($rowSets as $rows) {
            $this->register($rows);
        }

        $this->guards = new QueryGuardWork($rules, $guardRows ?? new InMemoryRowSetContainer($rowSets));
    }

    /** @internal Symfony calls this configurator after the adapter creates a shared row set. */
    public function register(BatchedRowSet|OptimisticRowSet $rows): void
    {
        $rows->assertCanEnroll($this->adapter);
        $table = $rows->mappingForCoordination()->table;
        $entry = $this->schedule[$table] ?? throw new \LogicException(sprintf('Unknown mapped table "%s".', $table));
        $id = $entry['id'];
        if (isset($this->rowSets[$id])) {
            throw new \LogicException(sprintf('Mapped row set "%s" is already registered.', $id));
        }

        $rows->enrollInCoordinator();
        $this->rowSets[$id] = $rows;
    }

    public function queryGuard(string $name): QueryGuard
    {
        return $this->guards->guard($name);
    }

    public function lockRow(string $table, MappedKey $key): void
    {
        $this->guards->lockRow($table, $key);
    }

    /** @param callable(): mixed $query */
    public function expectQuery(callable $query, mixed $expected, ?string $name = null): void
    {
        $this->guards->expectQuery($query, $expected, $name);
    }

    public function hasPendingChanges(): bool
    {
        return (
            $this->guards->hasPendingChanges()
            || array_any(
                $this->rowSets,
                static fn(BatchedRowSet|OptimisticRowSet $rowSet): bool => $rowSet->hasPendingChanges(),
            )
        );
    }

    public function flush(): void
    {
        $pending = [];
        $buffered = [];
        foreach ($this->rowSets as $definition => $rowSet) {
            if (!$rowSet->hasBufferedState()) {
                continue;
            }

            $buffered[] = $rowSet;
            if ($rowSet->hasPendingChanges()) {
                $table = $rowSet->mappingForCoordination()->table;
                $pending[$this->schedule[$table]['position']] = $definition;
            }
        }

        if (count($pending) > 1) {
            ksort($pending, SORT_NUMERIC);
        }
        $plans = [];
        foreach ($pending as $definition) {
            $plans[$definition] = $this->rowSets[$definition]->updatePlan();
        }

        $this->assertSupported($plans);
        $requests = $this->guards->requests($plans);
        if ([] !== $plans || $this->guards->hasPendingChanges()) {
            $this->adapter->assertActiveTransaction();
        }
        $this->guards->replay($requests, $this->adapter);

        if ([] !== $plans) {
            $tablePlans = [];
            foreach ($plans as $definition => $plan) {
                $tablePlans[$this->rowSets[$definition]->mappingForCoordination()->table] = $plan;
            }
            $this->adapter->flush($tablePlans);
        }

        $this->guards->clear();
        foreach ($buffered as $rowSet) {
            $rowSet->clear();
        }
    }

    public function clear(): void
    {
        $this->guards->clear();
        foreach ($this->rowSets as $rowSet) {
            $rowSet->clear();
        }
    }

    /** @param array<string, RowSetUpdatePlan> $plans */
    private function assertSupported(array $plans): void
    {
        $absent = [];
        $retainedByMembership = [];
        foreach ($plans as $definition => $plan) {
            $mapping = $this->rowSets[$definition]->mappingForCoordination();
            if (!$this->schedule[$mapping->table]['referenced']) {
                continue;
            }

            $steps =
                $plan->ordered
                ?? ([] === $plan->memberships ? $plan->rowUpdates : [...$plan->rowUpdates, ...$plan->memberships]);
            foreach ($steps as $row) {
                if ($row instanceof RowMembershipPlan) {
                    if (null === $row->retainedRowKeys) {
                        continue;
                    }
                    $id = $row->owner?->fingerprint() ?? '';
                    $retained = [];
                    foreach ($row->retainedRowKeys as $key) {
                        $retained[$key->fingerprint()] = true;
                    }
                    // A later reconciliation cannot undo a physical deletion.
                    $previous = $retainedByMembership[$definition][$id] ?? null;
                    $retainedByMembership[$definition][$id] = null === $previous
                        ? $retained
                        : array_intersect_key($previous, $retained);
                    continue;
                }

                $fingerprint = $row->key->fingerprint();
                if (
                    RowUpdatePlan::MODE_DELETE === $row->mode
                    || RowUpdatePlan::MODE_EXPECT === $row->mode
                    && RowUpdatePlan::EXPECTED_ABSENT === $row->expectedPresence
                ) {
                    $absent[$definition][$fingerprint] = true;
                    continue;
                }
                if (
                    RowUpdatePlan::MODE_REPLACE === $row->mode
                    || null !== $plan->ordered
                    && RowUpdatePlan::MODE_UPDATE !== $row->mode
                    && (
                        isset($absent[$definition][$fingerprint])
                        || self::excluded($mapping, $row->key, $retainedByMembership[$definition] ?? [])
                    )
                ) {
                    throw new \LogicException(sprintf(
                        'Cannot replace a row of referenced table "%s".',
                        $mapping->table,
                    ));
                }
            }
        }

        foreach ($plans as $definition => $plan) {
            $mapping = $this->rowSets[$definition]->mappingForCoordination();
            $owner = $mapping->owner;
            if (null === $owner) {
                continue;
            }

            $parentRows = $this->rowSets[$owner->definition] ?? null;
            if (!$parentRows?->hasBufferedState()) {
                continue;
            }
            $parent = $parentRows->mappingForCoordination();
            $check = static function (MappedKey $childKey) use (
                $owner,
                $parent,
                $parentRows,
                $absent,
                $retainedByMembership,
            ): void {
                $parentKey = $parent->key($owner->parentKey($childKey));
                $fingerprint = $parentKey->fingerprint();
                if (
                    isset($absent[$owner->definition][$fingerprint])
                    || self::excluded($parent, $parentKey, $retainedByMembership[$owner->definition] ?? [])
                    || $parentRows->hasPendingDeletion($fingerprint)
                ) {
                    throw new \LogicException(sprintf(
                        'Cannot retain mapped row %s because the flush leaves its parent %s absent from "%s".',
                        $childKey,
                        $parentKey,
                        $parent->table,
                    ));
                }
            };

            foreach ($plan->rowUpdates as $row) {
                if (!$row->writes() || RowUpdatePlan::MODE_DELETE === $row->mode) {
                    continue;
                }

                $check($row->key);
            }
            foreach ($plan->memberships as $membership) {
                foreach ($membership->retainedRowKeys ?? [] as $key) {
                    $check($key);
                }
            }
        }
    }

    /** @param array<string, array<string, true>> $memberships */
    private static function excluded(MappedRowSetMetadata $mapping, MappedKey $key, array $memberships): bool
    {
        if ([] === $memberships) {
            return false;
        }
        $id = [] === $mapping->ownerColumns ? '' : $mapping->ownerKey($key)->fingerprint();

        return isset($memberships[$id]) && !isset($memberships[$id][$key->fingerprint()]);
    }
}
