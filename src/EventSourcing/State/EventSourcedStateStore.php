<?php

declare(strict_types=1);

namespace Ultra\EventSourcedState;

use Ultra\EventSourcedState\Exception\UnknownEventSourcedEntityException;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;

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
     * @return T
     */
    public function load(string $entityClass, DomainIdentifier ...$identifiers): object
    {
        [$states] = $this->replay([[$entityClass, $identifiers]]);

        /** @var array{T} $states */
        return $states[0];
    }

    /**
     * Replay one combined query and guard all requested states with its final checkpoint.
     *
     * @template K of array-key
     * @param array<K, array{class-string, list<DomainIdentifier>}> $requests
     * @return array{array<K, object>, AppendCondition}
     */
    public function loadMany(array $requests): array
    {
        if ([] === $requests) {
            return [[], new AppendCondition(Checkpoint::beginning(), StreamQuery::none())];
        }

        [$states, $page] = $this->replay($requests);

        return [$states, $page->appendCondition()];
    }

    /**
     * @template T of object
     * @param class-string<T> $entityClass
     * @return EventSourcedEntityLoader<T>
     */
    private function loader(string $entityClass): EventSourcedEntityLoader
    {
        $loader = $this->loaders[$entityClass] ?? null;
        if (!$loader instanceof EventSourcedEntityLoader) {
            throw new UnknownEventSourcedEntityException($entityClass);
        }

        /** @var EventSourcedEntityLoader<T> $loader Each registered loader creates its indexed entity class. */
        return $loader;
    }

    /**
     * @template K of array-key
     * @param non-empty-array<K, array{class-string, array<array-key, DomainIdentifier>}> $requests
     * @return array{array<K, object>, LoadResult}
     */
    private function replay(array $requests): array
    {
        $store = $this->eventStore ?? throw new \LogicException(sprintf(
            'EventSourcedStateStore cannot load %s because no event store was configured.',
            $requests[array_key_first($requests)][0],
        ));

        $loaders = [];
        $queries = [];
        $states = [];
        foreach ($requests as $key => [$entityClass, $identifiers]) {
            $loader = $this->loader($entityClass);
            $loaders[$key] = $loader;
            $queries[$key] = $loader->query(...$identifiers);
            $states[$key] = $loader->create();
        }

        $query = StreamQuery::anyOf(...array_values($queries));
        $checkpoint = Checkpoint::beginning();
        while (true) {
            $page = $store->load($query, from: $checkpoint);
            foreach ($loaders as $key => $loader) {
                $loader->apply($states[$key], $page->events, $queries[$key]);
            }
            if (!$page->hasMore) {
                return [$states, $page];
            }

            $checkpoint = $page->checkpoint;
            unset($page);
        }
    }
}
