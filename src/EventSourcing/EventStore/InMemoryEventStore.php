<?php

declare(strict_types=1);

namespace Ultra\EventStore;

use Ultra\EventStore\Exception\ConcurrencyException;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

final class InMemoryEventStore implements EventStore
{
    /** @var InMemoryArray<list<Event>> */
    private readonly InMemoryArray $events;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
        ?InMemoryStorage $storage = null,
        string $name = 'default',
    ) {
        /** @var list<Event> $events */
        $events = [];
        $this->events = $storage?->array(self::class . ':' . $name, $events) ?? new InMemoryArray($events);
    }

    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): LoadResult {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('Event-store batch size must be at least 1.');
        }

        if ($query->isEmpty()) {
            return new LoadResult([], $to ?? $from ?? Checkpoint::beginning(), $query);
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

        foreach ($events as $event) {
            $this->appendOne($event);
        }
    }

    private function appendOne(Event $event): void
    {
        $this->events->values[] = new Event(
            eventType: $event->eventType,
            payload: $event->payload,
            domainIds: $event->domainIds,
            recordedAt: $this->clock->now(),
            metadata: $event->metadata,
        );
    }

    private function loadEvents(StreamQuery $query, ?Checkpoint $from, ?Checkpoint $to, int $batchSize): LoadResult
    {
        $rows = [];
        $limit = $batchSize + 1;

        foreach ($this->events->values as $index => $event) {
            $sequence = new Sequence($index + 1);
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

        if (null !== $to && !$hasMore) {
            return new LoadResult($events, $to, $query);
        }

        $checkpoint = $from ?? Checkpoint::beginning();
        foreach ($rows as [$sequence]) {
            $checkpoint = $checkpoint->record($sequence, inGap: false);
        }

        return new LoadResult($events, $checkpoint, $query, $hasMore);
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
