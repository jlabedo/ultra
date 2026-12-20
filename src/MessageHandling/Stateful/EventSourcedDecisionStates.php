<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\Postgres\Future;
use Ultra\Postgres\Futures;

/** @phpstan-import-type Plan from StateBindings */
final readonly class EventSourcedDecisionStates
{
    public function __construct(
        private EventSourcedStateStore $stateStore,
        private EventStore $eventStore,
    ) {}

    /** @return Plan|null */
    public static function bindings(HandlerMatchContext $ctx): ?array
    {
        return StateBindings::analyze(
            $ctx,
            self::isStateClass(...),
            self::getTagProperties(...),
            optionalDependentIds: true,
        );
    }

    /**
     * @param Plan $config
     * @param array<int, array<array-key,mixed>> $ids
     * @return Future<array{array<int,object>, ?AppendCondition}>
     */
    public function loadRound(array $config, array $ids, bool $observe): Future
    {
        /** @var array<int, array{\Ultra\EventSourcedState\EventSourcedEntityLoader<object>, list<DomainIdentifier>, StreamQuery}> $prepared */
        $prepared = [];
        foreach ($ids as $position => $tagValues) {
            $binding = $config['bindings'][$position];
            $identifiers = self::identifiers($binding['parameterName'], $tagValues);
            $loader = $this->stateStore->loader($binding['stateClass']);
            $prepared[$position] = [$loader, $identifiers, $loader->query(...$identifiers)];
        }

        $query = StreamQuery::anyOf(...array_map(static fn(array $state): StreamQuery => $state[2], $prepared));
        $first = $this->eventStore
            ->load($query)
            ->then(static function (LoadResult $page) use ($prepared): array {
                $states = [];
                foreach ($prepared as $position => [$loader, $identifiers]) {
                    $states[$position] = $loader->hydrate($page->events, ...$identifiers);
                }
                return [$states, $page->checkpoint, $page->hasMore];
            });

        return Futures::after($first, function (array $start) use ($query, $prepared, $observe): array {
            [$states, $checkpoint, $more] = $start;
            while ($more) {
                $page = $this->eventStore->load($query, from: $checkpoint)->await();
                foreach ($prepared as $position => [$loader, , $filter]) {
                    $loader->apply($states[$position], $page->events, $filter);
                }
                $checkpoint = $page->checkpoint;
                $more = $page->hasMore;
                unset($page);
            }
            return [$states, $observe ? new AppendCondition($checkpoint, $query) : null];
        });
    }

    /**
     * @param array<array-key, mixed> $tagValues
     * @return list<DomainIdentifier>
     */
    private static function identifiers(string $parameterName, array $tagValues): array
    {
        $identifiers = [];
        foreach ($tagValues as $tag => $id) {
            if (!is_string($id) && !$id instanceof \Stringable) {
                throw new \LogicException(sprintf(
                    'Id of state parameter "%s" for tag "%s" must be string or Stringable, got %s.',
                    $parameterName,
                    $tag,
                    get_debug_type($id),
                ));
            }
            $identifiers[] = new DomainIdentifier((string) $tag, $id);
        }

        return $identifiers;
    }

    private static function isStateClass(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        return [] !== new \ReflectionClass($class)->getAttributes(EventSourcedEntity::class);
    }

    /**
     * @param class-string $stateClass
     * @return array<array-key, string>
     */
    private static function getTagProperties(string $stateClass): array
    {
        $ref = new \ReflectionClass($stateClass);
        $attributes = $ref->getAttributes(EventSourcedEntity::class);
        if ([] === $attributes) {
            throw new \LogicException(sprintf('State class %s is not marked with #[EventSourcedEntity].', $stateClass));
        }

        $entity = $attributes[0]->newInstance();
        if ([] === $entity->tags) {
            throw new \LogicException(sprintf(
                'State class %s must declare at least one event-sourced tag.',
                $stateClass,
            ));
        }
        $properties = [];
        foreach ([...$entity->scope, ...$entity->tags] as $tag) {
            $properties[$tag] = $tag . 'Id';
        }

        return $properties;
    }
}
