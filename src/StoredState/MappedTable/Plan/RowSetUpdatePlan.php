<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

/**
 * Immutable row-set mutation plan prepared by a row set before it reaches an adapter.
 */
final readonly class RowSetUpdatePlan
{
    /**
     * @param list<RowUpdatePlan> $rowUpdates
     * @param list<RowMembershipPlan> $memberships
     * @param list<RowUpdatePlan|RowMembershipPlan>|null $ordered Compacted Batched instructions in per-key order with membership barriers.
     *     Optimistic plans group removals before writes and have no journal.
     */
    public function __construct(
        public array $rowUpdates,
        public array $memberships,
        public ?array $ordered = null,
    ) {}
}
