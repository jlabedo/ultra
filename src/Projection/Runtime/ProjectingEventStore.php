<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\Projection\Coordination\ProjectionActivityRecorder;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** The single projection integration point for direct and unit-of-work appends. */
final readonly class ProjectingEventStore implements EventStore
{
    public function __construct(
        private EventStore $inner,
        private ProjectionCatalog $catalog,
        private ProjectionActivityRecorder $activityRecorder,
        private TransactionManager $transactions,
        private ProjectionStateRepository $states,
    ) {}

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        return $this->inner->load($query, $from, $to, $batchSize);
    }

    /** @param list<Event> $events */
    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        if ([] === $events) {
            $this->inner->append($events, ...$appendConditions);

            return;
        }
        $candidates = [];
        foreach ($this->catalog->enabledDefinitions(synchronousOnly: true) as $definition) {
            $matching = array_values(array_filter($events, $definition->handles(...)));
            if ([] !== $matching) {
                $candidates[] = [$definition, $matching];
            }
        }

        if ([] === $candidates) {
            $buckets = $this->activityRecorder->touchedBuckets($events);
            $this->transactions->transactional(
                function () use ($events, $appendConditions, $buckets): void {
                    $this->inner->append($events, ...$appendConditions);
                    $this->activityRecorder->recordBuckets($buckets);
                },
                [] === $buckets ? TransactionMode::JoinIfActive : TransactionMode::JoinOrStart,
            );

            return;
        }

        $this->transactions->transactional(
            function () use ($events, $appendConditions, $candidates): void {
                $projectionIds = [];
                foreach ($candidates as [$definition, $matching]) {
                    foreach ($matching as $event) {
                        if (!isset($event->domainIds[$definition->partitionDimension])) {
                            throw new \InvalidArgumentException(
                                'Managed projection events must carry their partition identifier.',
                            );
                        }
                    }
                    $projectionIds[] = $definition->projectionId;
                }
                $this->states->lockForAppend($projectionIds);
                // Read after the barriers are held so READ COMMITTED sees changes committed during the wait.
                $states = $this->states->findMany($projectionIds);
                $live = [];
                foreach ($candidates as [$definition, $matching]) {
                    $projectionId = $definition->projectionId;
                    $state = $states[$projectionId] ?? null;
                    if (null === $state) {
                        continue;
                    }
                    if ($definition->fingerprint !== $state->fingerprint) {
                        throw new \LogicException(
                            'Writer has an incompatible managed projection "' . $projectionId . '".',
                        );
                    }
                    if (ProjectionPhase::Live === $state->phase) {
                        $live[] = [$this->catalog->runtime($projectionId), $matching];
                    }
                }
                $this->inner->append($events, ...$appendConditions);
                $applied = [];
                foreach ($live as [$runtime, $matching]) {
                    $runtime->applyBatch($matching);
                    $applied[] = $runtime->projectionId();
                }
                $this->activityRecorder->record($events, $applied);
            },
            TransactionMode::JoinOrStart,
        );
    }
}
