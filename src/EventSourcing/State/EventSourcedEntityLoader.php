<?php

declare(strict_types=1);

namespace Ultra\EventSourcedState;

use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\Event;
use Ultra\EventStore\StreamQuery;

/** @template TState of object = object */
interface EventSourcedEntityLoader
{
    public function query(DomainIdentifier ...$identifiers): StreamQuery;

    /** @return TState */
    public function create(): object;

    /**
     * Apply only the events matching this state's query.
     * @param TState $state
     * @param iterable<Event> $events
     */
    public function apply(object $state, iterable $events, StreamQuery $query): void;
}
