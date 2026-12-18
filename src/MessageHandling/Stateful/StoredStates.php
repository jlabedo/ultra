<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;
use Ultra\StateStore\Exception\StateNotFoundException;
use Ultra\StateStore\StateMetadataRegistry;
use Ultra\StateStore\StateStore;

/** @phpstan-import-type Plan from StateBindings */
final readonly class StoredStates
{
    public function __construct(
        private StateStore $stateStore,
        private StateMetadataRegistry $metadataRegistry,
    ) {}

    /**
     * @param array<array-key, mixed> $scopes
     * @return Plan|null
     */
    public static function bindings(HandlerMatchContext $ctx, array $scopes = []): ?array
    {
        /** @var array<class-string, list<string>> $scopes Compiled by StateStoreCompilerPass. */
        return StateBindings::analyze(
            $ctx,
            self::isStateClass(...),
            /** @param class-string $class */
            static fn(string $class): array => self::getStateIdProperties($class, $scopes[$class] ?? []),
            nullableStates: true,
        );
    }

    /**
     * @param Plan $config
     * @return list<?object>
     */
    public function load(array $config, object $message, bool $observe): array
    {
        return StateBindings::load($config, $message, function (array $ids) use ($config, $observe): array {
            $states = [];
            foreach ($ids as $position => $values) {
                $binding = $config['bindings'][$position];
                $stateClass = $binding['stateClass'];
                $id = self::stateId($binding['parameterName'], $values['']);
                /** @var array<string, mixed> $scope */
                $scope = 1 === count($values) ? [] : array_diff_key($values, ['' => true]);
                $state = $this->stateStore->load($stateClass, $id, $scope);
                if (null === $state && !$binding['allowsNull']) {
                    throw new StateNotFoundException($stateClass, $id);
                }
                if ($observe) {
                    if (null === $state) {
                        $this->stateStore->expectMissing($stateClass, $id, $scope);
                    } else {
                        $this->stateStore->expect($state);
                    }
                }

                $states[$position] = $state;
            }

            return $states;
        });
    }

    public function apply(object $effect): void
    {
        if ($effect instanceof Delete) {
            $this->stateStore->deleteState($effect->state);
            return;
        }

        if ($this->metadataRegistry->has($effect::class)) {
            $this->stateStore->save($effect);
        }
    }

    private static function stateId(string $parameterName, mixed $id): int|string|object
    {
        if (!is_string($id) && !is_int($id) && !is_object($id)) {
            throw new \LogicException(sprintf(
                'Id of state parameter "%s" must be string, int, or object, got %s.',
                $parameterName,
                get_debug_type($id),
            ));
        }

        return $id;
    }

    private static function isStateClass(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        return [] !== new \ReflectionClass($class)->getAttributes(State::class);
    }

    /**
     * @param class-string $stateClass
     * @param list<string> $scope
     * @return array<string, string>
     */
    private static function getStateIdProperties(string $stateClass, array $scope): array
    {
        $reflection = new \ReflectionClass($stateClass);
        foreach ($reflection->getProperties() as $property) {
            if ([] !== $property->getAttributes(StateId::class)) {
                return ['' => $property->getName()] + array_combine($scope, $scope);
            }
        }

        throw new \LogicException(sprintf('State class %s has no property marked with #[StateId].', $stateClass));
    }
}
