<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

use Ultra\MappedTable\Guard\QueryGuardRules;
use Ultra\MappedTable\Guard\QueryGuardWork;
use Ultra\MappedTable\Plan\RowSetDependencies;
use Ultra\MappedTable\Plan\RowSetUpdatePlan;
use Ultra\MappedTable\Plan\RowUpdatePlan;
use Ultra\UnitOfWork\UnitOfWorkParticipant;

/** Coordinates the defined row sets that persist in one transaction. */
final readonly class MappedTableUnitOfWork implements UnitOfWorkParticipant
{
    /** @var array<string, MappedRowSet> */
    private array $rowSets;

    /** @var array<string, MappedRowSetMetadata> */
    private array $mappings;

    /** @var array<string, bool> */
    private array $referenced;

    private QueryGuardWork $guards;

    /**
     * @param array<string, MappedRowSet> $rowSets Keyed by row set ID when used with declared dependencies or guards.
     * @param array<string, bool>|null $compiledSchedule Supplied by the container compiler.
     * @param list<QueryGuardDefinition>|QueryGuardRules $queryGuards
     */
    public function __construct(
        array $rowSets,
        private MappedTableAdapter $adapter,
        ?array $compiledSchedule = null,
        array|QueryGuardRules $queryGuards = [],
    ) {
        $mappings = [];
        foreach ($rowSets as $definition => $rowSet) {
            $rowSet->assertCanEnroll($adapter);
            $mappings[$definition] = $rowSet->mappingForCoordination();
        }

        $schedule = $compiledSchedule ?? RowSetDependencies::compile($mappings);
        $rules = $queryGuards instanceof QueryGuardRules
            ? $queryGuards
            : QueryGuardRules::compile($queryGuards, $mappings);
        $orderedRowSets = [];
        foreach (array_keys($schedule) as $definition) {
            $rowSet = $rowSets[$definition];
            $rowSet->enrollInCoordinator();
            $orderedRowSets[$definition] = $rowSet;
        }

        $this->guards = new QueryGuardWork($rules, $orderedRowSets);
        $this->rowSets = $orderedRowSets;
        $this->mappings = $mappings;
        $this->referenced = $schedule;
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
            || array_any($this->rowSets, static fn(MappedRowSet $rowSet): bool => $rowSet->hasPendingChanges())
        );
    }

    public function flush(): void
    {
        // Resolving a root observation can register checks on another table.
        foreach ($this->rowSets as $rowSet) {
            $rowSet->finishReads();
        }
        $plans = [];
        $buffered = [];
        foreach ($this->rowSets as $definition => $rowSet) {
            if (!$rowSet->hasBufferedState()) {
                continue;
            }

            $buffered[] = $rowSet;
            if ($rowSet->hasPendingChanges()) {
                $plans[$definition] = $rowSet->updatePlan();
            }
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
                $tablePlans[$this->mappings[$definition]->table] = $plan;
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
            if (!$this->referenced[$definition]) {
                continue;
            }

            foreach ($plan->rowUpdates as $row) {
                if (RowUpdatePlan::MODE_REPLACE === $row->mode) {
                    throw new \LogicException(sprintf(
                        'Cannot replace a row of referenced table "%s".',
                        $this->mappings[$definition]->table,
                    ));
                }

                if (
                    RowUpdatePlan::MODE_DELETE === $row->mode
                    || RowUpdatePlan::MODE_EXPECT === $row->mode
                    && RowUpdatePlan::EXPECTED_ABSENT === $row->expectedPresence
                ) {
                    $absent[$definition][$row->key->fingerprint()] = true;
                }
            }
            foreach ($plan->memberships as $membership) {
                if (null === $membership->retainedRowKeys) {
                    continue;
                }

                $keys = array_map(
                    static fn(MappedKey $key): string => $key->fingerprint(),
                    $membership->retainedRowKeys,
                );
                $retainedByMembership[$definition][$membership->owner?->fingerprint() ?? ''] = array_fill_keys(
                    $keys,
                    true,
                );
            }
        }

        foreach ($plans as $definition => $plan) {
            $mapping = $this->mappings[$definition];
            $owner = $mapping->owner;
            if (null === $owner) {
                continue;
            }

            $parentRows = $this->rowSets[$owner->definition];
            if (!$parentRows->hasBufferedState()) {
                continue;
            }
            $parent = $this->mappings[$owner->definition];
            $check = static function (MappedKey $childKey) use (
                $owner,
                $parent,
                $parentRows,
                $absent,
                $retainedByMembership,
            ): void {
                $parentKey = $parent->key($owner->parentKey($childKey));
                $fingerprint = $parentKey->fingerprint();
                $removed = isset($absent[$owner->definition][$fingerprint]);
                $parentMemberships = $retainedByMembership[$owner->definition] ?? [];
                if ([] !== $parentMemberships) {
                    $id = [] === $parent->ownerColumns ? '' : $parent->ownerKey($parentKey)->fingerprint();
                    $retained = $parentMemberships[$id] ?? null;
                    $removed = $removed || null !== $retained && !isset($retained[$fingerprint]);
                }

                if ($removed || $parentRows->hasPendingDeletion($fingerprint)) {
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
}
