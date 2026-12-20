<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;

final class InMemoryEventStore implements EventStore
{
    use LoadsStreamsIndividually;

    private static ?int $nextSequence = null;

    /** @var InMemoryArray<array<int, Event>> */
    private readonly InMemoryArray $events;

    public function __construct(?InMemoryStorage $storage = null, string $name = 'default')
    {
        /** @var array<int, Event> $events */
        $events = [];
        $this->events = $storage?->array(self::class . ':' . $name, $events) ?? new InMemoryArray($events);
    }

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return Futures::value(new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query, sequences: []));
        }

        return Futures::value($this->loadEvents($query, $from, $to, $batchSize));
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        foreach ($appendConditions as $appendCondition) {
            if (
                []
                !== $this->load(
                    $appendCondition->query,
                    from: $appendCondition->checkpoint,
                    batchSize: 1,
                )->await()->events
            ) {
                throw new ConcurrencyException($appendCondition->query->describe());
            }
        }

        if ([] === $events) {
            return;
        }

        self::$nextSequence ??= (int) (microtime(true) * 1_000_000);
        foreach ($events as $event) {
            $this->events->values[self::$nextSequence++] = $event;
        }
    }

    private function loadEvents(StreamQuery $query, ?Checkpoint $from, ?Checkpoint $to, int $batchSize): LoadResult
    {
        $rows = [];
        $limit = $batchSize + 1;

        foreach ($this->events->values as $number => $event) {
            $sequence = new Sequence($number);
            if (
                !$query->matches($event)
                || $this->wasAlreadySeen($sequence, $from)
                || $this->isOutsideBound($sequence, $to)
            ) {
                continue;
            }

            $rows[] = [$sequence, $event];
            if (count($rows) === $limit) {
                break;
            }
        }

        $hasMore = count($rows) > $batchSize;
        if ($hasMore) {
            array_pop($rows);
        }

        $events = array_map(static fn(array $row): Event => $row[1], $rows);
        $sequences = array_map(static fn(array $row): int => $row[0]->value, $rows);

        if (null !== $to && !$hasMore) {
            return new LoadResult($events, $to, $query, sequences: $sequences);
        }

        $checkpoint = [] === $rows ? $from ?? Checkpoint::beginning() : Checkpoint::at($rows[array_key_last($rows)][0]);

        return new LoadResult($events, $checkpoint, $query, $hasMore, $sequences);
    }

    private function wasAlreadySeen(Sequence $sequence, ?Checkpoint $from): bool
    {
        return null !== $from && $from->contains($sequence);
    }

    private function isOutsideBound(Sequence $sequence, ?Checkpoint $to): bool
    {
        return null !== $to && !$to->contains($sequence);
    }
}
