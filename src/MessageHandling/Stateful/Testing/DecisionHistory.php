<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Testing;

use Ultra\Events\EventRegistryInterface;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\Mapper\UltraNormalizer;
use Ultra\Time\ClockInterface;
use Ultra\Time\Instant;

/** @internal Read and seed a scenario's journal through the application's event mappings. */
final readonly class DecisionHistory
{
    public const string REQUIREMENTS = 'Decision history requires an EventStore, an event registry and an UltraNormalizer.';

    public function __construct(
        private EventStore $store,
        private EventRegistryInterface $registry,
        private UltraNormalizer $normalizer,
        private ?ClockInterface $clock,
    ) {}

    /** @param list<object> $events */
    public function append(array $events): void
    {
        $batch = [];
        foreach ($events as $event) {
            $name = $this->registry->getName($event::class) ?? throw new \InvalidArgumentException(sprintf(
                'Unregistered event %s.',
                $event::class,
            ));
            $ids = $this->registry->getDomainIdentifiers($event);
            if ([] === $ids) {
                throw new \InvalidArgumentException(sprintf(
                    'History event %s needs a domain identifier.',
                    $event::class,
                ));
            }
            $payload = $this->normalizer->toScalar($event);
            if (!is_array($payload)) {
                throw new \LogicException(sprintf('Event %s must normalize to an array.', $event::class));
            }
            $occurredAt = $this->registry->getOccurredAt($event);
            $batch[] = new Event(
                $name,
                $payload,
                $ids,
                null === $occurredAt ? $this->clock?->instant() : Instant::fromDateTime($occurredAt),
            );
        }
        $this->store->append($batch);
    }

    public function checkpoint(): Checkpoint
    {
        $query = StreamQuery::all();
        $from = null;
        do {
            $page = $this->store->load($query, from: $from)->await();
            $from = $page->checkpoint;
        } while ($page->hasMore);

        return $from;
    }

    /** @return list<object> */
    public function since(Checkpoint $from): array
    {
        $query = StreamQuery::all();
        $events = [];
        do {
            $page = $this->store->load($query, from: $from)->await();
            foreach ($page->events as $event) {
                $class = $this->registry->getClass($event->eventType);
                if (null === $class || !class_exists($class)) {
                    throw new \LogicException(sprintf('Unknown stored event type "%s".', $event->eventType));
                }
                $events[] = $this->normalizer->fromScalar($event->payload, $class);
            }
            $from = $page->checkpoint;
        } while ($page->hasMore);

        return $events;
    }
}
