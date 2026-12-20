<?php

declare(strict_types=1);

namespace Ultra\EventSourcedState;

use Ultra\EventSourcedState\Exception\UnknownEventSourcedEntityException;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;

final readonly class EventSourcedStateStore
{
    /**
     * @param array<class-string, EventSourcedEntityLoader> $loaders
     */
    public function __construct(
        private array $loaders,
        private ?EventStore $eventStore = null,
    ) {}

    /**
     * @template T of object
     *
     * @param class-string<T> $entityClass
     *
     * @return Future<T>
     */
    public function load(string $entityClass, DomainIdentifier ...$identifiers): Future
    {
        $loader = $this->loader($entityClass);

        if (!$this->eventStore instanceof EventStore) {
            throw new \LogicException(sprintf(
                'EventSourcedStateStore cannot load %s because no event store was configured.',
                $entityClass,
            ));
        }

        $store = $this->eventStore;
        $query = $loader->query(...$identifiers);
        $first = $store
            ->load($query, from: Checkpoint::beginning())
            ->then(static fn(LoadResult $page): array => [
                $loader->hydrate($page->events, ...$identifiers),
                $page->hasMore ? $page->checkpoint : null,
            ]);

        return Futures::after($first, static function (array $start) use ($loader, $query, $store): object {
            [$state, $from] = $start;
            while (null !== $from) {
                $page = $store->load($query, from: $from)->await();
                $loader->apply($state, $page->events, $query);
                $from = $page->hasMore ? $page->checkpoint : null;
                unset($page);
            }
            return $state;
        });
    }

    /**
     * @template T of object
     * @param class-string<T> $entityClass
     * @return EventSourcedEntityLoader<T>
     */
    public function loader(string $entityClass): EventSourcedEntityLoader
    {
        $loader = $this->loaders[$entityClass] ?? null;
        if (!$loader instanceof EventSourcedEntityLoader) {
            throw new UnknownEventSourcedEntityException($entityClass);
        }

        /** @var EventSourcedEntityLoader<T> $loader Registered loaders hydrate their indexed entity class. */
        return $loader;
    }
}
