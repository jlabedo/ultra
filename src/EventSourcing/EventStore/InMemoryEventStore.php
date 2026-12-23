<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;

final class InMemoryEventStore implements EventStore
{
    use LoadsStreamsIndividually;

    private static ?int $nextSequence = null;

    /** @var InMemoryArray<array{sequences: list<int>, events: list<Event>}> */
    private readonly InMemoryArray $events;

    protected function defaultBatchSize(): int
    {
        return $this->defaultBatchSize;
    }

    public function __construct(
        ?InMemoryStorage $storage = null,
        string $name = 'default',
        private readonly int $defaultBatchSize = EventStore::DEFAULT_BATCH_SIZE,
    ) {
        if ($defaultBatchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        /** @var array{sequences: list<int>, events: list<Event>} $events */
        $events = ['sequences' => [], 'events' => []];
        $this->events = $storage?->array(self::class . ':' . $name, $events) ?? new InMemoryArray($events);
    }

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        ?int $batchSize = null,
    ): LoadResult {
        $batchSize ??= $this->defaultBatchSize;
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query, sequences: []);
        }

        return $this->loadEvents($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        foreach ($appendConditions as $appendCondition) {
            if ([] !== $this->load($appendCondition->query, from: $appendCondition->checkpoint, batchSize: 1)->events) {
                throw new ConcurrencyException($appendCondition->query->describe());
            }
        }

        if ([] === $events) {
            return;
        }

        self::$nextSequence ??= (int) (microtime(true) * 1_000_000);
        foreach ($events as $event) {
            $this->events->values['sequences'][] = self::$nextSequence++;
            $this->events->values['events'][] = $event;
        }
    }

    private function loadEvents(StreamQuery $query, ?Checkpoint $from, ?Checkpoint $to, int $batchSize): LoadResult
    {
        $journal = $this->events->values;
        $start = null === $from ? 0 : $this->offsetAfter($from);
        $end = null === $to ? count($journal['events']) : $this->offsetAfter($to);
        $checkVisibility = false;
        if (null === $start || null === $end) {
            $checkVisibility = true;
            $start = 0;
            $end = count($journal['events']);
        }

        $events = [];
        $sequences = [];
        $hasMore = false;
        for ($i = $start; $i < $end; ++$i) {
            $event = $journal['events'][$i];
            if (!$query->matches($event)) {
                continue;
            }

            $number = $journal['sequences'][$i];
            if ($checkVisibility) {
                $sequence = new Sequence($number);
                if ($from?->contains($sequence) || null !== $to && !$to->contains($sequence)) {
                    continue;
                }
            }
            if (count($events) === $batchSize) {
                $hasMore = true;
                break;
            }
            $events[] = $event;
            $sequences[] = $number;
        }

        if (null !== $to && !$hasMore) {
            return new LoadResult($events, $to, $query, sequences: $sequences);
        }

        $checkpoint = [] === $sequences
            ? $from ?? Checkpoint::beginning()
            : Checkpoint::at(new Sequence($sequences[array_key_last($sequences)]));

        return new LoadResult($events, $checkpoint, $query, $hasMore, $sequences);
    }

    /** Other stores and rolled-back appends leave gaps in the sequence numbers. */
    private function offsetAfter(Checkpoint $checkpoint): ?int
    {
        if ([] === $checkpoint->snapshots) {
            return 0;
        }
        $snapshot = $checkpoint->snapshots[0];
        if (1 !== count($checkpoint->snapshots) || null !== $snapshot->xmax) {
            // Transaction visibility requires the full membership check.
            return null;
        }

        $sequences = $this->events->values['sequences'];
        $low = 0;
        $high = count($sequences);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($sequences[$middle] <= $snapshot->through) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
