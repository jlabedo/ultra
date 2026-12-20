<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Exception\StateNotFoundException;
use Ultra\StateStore\StateDeclarations;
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
     * @param array<array-key, mixed> $config
     * @return Plan|null
     */
    public static function bindings(HandlerMatchContext $ctx, array $config = []): ?array
    {
        /** @var StateDeclarations|null $declarations */
        $declarations = $config[StateDeclarations::class] ?? null;

        return StateBindings::analyze(
            $ctx,
            self::isStateClass(...),
            /** @param class-string $class */
            static function (string $class) use ($declarations): array {
                $states = $declarations ?? new StateDeclarations();
                $scope = array_keys($states->scopeFor($class));

                return ['' => $states->get($class)->idProperty->getName()] + array_combine($scope, $scope);
            },
            optionalDependentIds: false,
        );
    }

    /**
     * @param Plan $config
     * @param array<int, array<array-key,mixed>> $ids
     * @return array<int,?object>
     */
    public function loadRound(array $config, array $ids, bool $observe): array
    {
        $groups = [];
        $requests = [];
        foreach ($ids as $position => $values) {
            $binding = $config['bindings'][$position];
            $class = $binding['stateClass'];
            $id = self::stateId($binding['parameterName'], $values['']);
            /** @var array<string, mixed> $scope */
            $scope = 1 === count($values) ? [] : array_diff_key($values, ['' => true]);
            if (1 === count($ids)) {
                $state = $this->stateStore->load($class, $id, $scope)->await();
                $this->check($state, $class, $id, $scope, $binding['allowsNull'], $observe);
                return [$position => $state];
            }
            $key = [] === $scope ? $class : $class . ':' . $this->stateStore->scopeFingerprint($class, $scope);
            $groups[$key] ??= ['class' => $class, 'scope' => $scope, 'ids' => []];
            $requests[$position] = [$key, count($groups[$key]['ids']), $id];
            $groups[$key]['ids'][] = $id;
        }

        $reads = [];
        foreach ($groups as $key => $group) {
            $reads[$key] = $this->stateStore->loadMany($group['class'], $group['ids'], $group['scope']);
        }

        // Register expectations in parameter order, only after ruling out a required miss.
        $states = [];
        foreach ($requests as $position => [$key, $offset, $id]) {
            $state = $reads[$key]->await()[$offset];
            $binding = $config['bindings'][$position];
            $this->check($state, $binding['stateClass'], $id, $groups[$key]['scope'], $binding['allowsNull'], $observe);
            $states[$position] = $state;
        }
        return $states;
    }

    /**
     * @param class-string $class
     * @param array<string,mixed> $scope
     */
    private function check(
        ?object $state,
        string $class,
        int|string|object $id,
        array $scope,
        bool $allowsNull,
        bool $observe,
    ): void {
        if (null === $state && !$allowsNull) {
            throw new StateNotFoundException($class, $id);
        }
        if (!$observe) {
            return;
        }
        if (null === $state) {
            $this->stateStore->expectMissing($class, $id, $scope);
        } else {
            $this->stateStore->expect($state);
        }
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
}
