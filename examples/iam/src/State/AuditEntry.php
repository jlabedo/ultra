<?php

declare(strict_types=1);

namespace IamExample\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateColumn;
use Ultra\StateStore\Attribute\StateId;
use Ultra\Time\Instant;

#[State(tableId: 'iam_audit')]
final readonly class AuditEntry
{
    public function __construct(
        #[StateId(column: 'entry_id')]
        public string $entryId,
        #[StateColumn('tenant_id')]
        public string $tenantId,
        #[StateColumn('actor_id')]
        public string $actorId,
        public string $operation,
        public string $target,
        #[StateColumn('occurred_at')]
        public Instant $occurredAt,
        public string $snapshot,
    ) {}
}
