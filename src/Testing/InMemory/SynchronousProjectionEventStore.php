<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\Projection\ProjectionCatalog;
use Ultra\Projection\ProjectionPhase;
use Ultra\Projection\ProjectionRebuilder;
use Ultra\Projection\ProjectionStateRepository;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** @internal Activates synchronous projections on demand in the in-memory test profile. */
final readonly class SynchronousProjectionEventStore implements EventStore
{
    public function __construct(
        private EventStore $inner,
        private ProjectionCatalog $catalog,
        private ProjectionStateRepository $states,
        private ProjectionRebuilder $rebuilder,
        private TransactionManager $transactions,
        private bool $activateSynchronousProjections,
    ) {}

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        return $this->inner->load($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        $activate = [];
        if ($this->activateSynchronousProjections && [] !== $events) {
            foreach ($this->catalog->synchronousRuntimes() as $runtime) {
                if (
                    !array_any($events, $runtime->definition()->handles(...))
                    || ProjectionPhase::Live === $this->states->find($runtime->projectionId())?->phase
                ) {
                    continue;
                }

                $activate[] = $runtime;
            }
        }

        if ([] === $activate) {
            $this->inner->append($events, ...$appendConditions);

            return;
        }

        $this->transactions->transactional(function () use ($activate, $events, $appendConditions): void {
            foreach ($activate as $runtime) {
                $this->rebuilder->activate($runtime);
            }
            $this->inner->append($events, ...$appendConditions);
        }, TransactionMode::JoinOrStart);
    }
}
