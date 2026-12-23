<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\EventSourcedStateStore;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\DomainIdentifier;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;

/** @phpstan-import-type Plan from StateBindings */
final readonly class EventSourcedDecisionStates
{
    public function __construct(
        private EventSourcedStateStore $stateStore,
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
     * @return array{list<?object>, list<AppendCondition>}
     */
    public function load(array $config, object $message): array
    {
        $appendConditions = [];
        $states = StateBindings::load($config, $message, function (array $ids) use (
            $config,
            &$appendConditions,
        ): array {
            $requests = [];
            foreach ($ids as $position => $tagValues) {
                $binding = $config['bindings'][$position];
                $requests[$position] = [
                    $binding['stateClass'],
                    self::identifiers($binding['parameterName'], $tagValues),
                ];
            }

            [$states, $condition] = $this->stateStore->loadMany($requests);
            $appendConditions[] = $condition;

            return $states;
        });

        return [$states, $appendConditions];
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
