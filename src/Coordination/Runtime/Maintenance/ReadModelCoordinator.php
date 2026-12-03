<?php

declare(strict_types=1);

namespace Ultra\Coordination\Maintenance;

final readonly class ReadModelCoordinator
{
    private const int SHARED_MAX_STEPS = 100;

    /** @var array<string, ReadModelMaintenance> */
    private array $models;

    /** @param array<array-key, mixed> $models Map of model identifiers to maintenance implementations. */
    public function __construct(array $models)
    {
        $validated = [];
        foreach ($models as $id => $model) {
            if (!\is_string($id) || '' === $id) {
                throw new \InvalidArgumentException(
                    'Read model maintenance identifiers must be non-empty string keys.',
                );
            }
            if (!$model instanceof ReadModelMaintenance) {
                throw new \InvalidArgumentException(\sprintf(
                    'Read model "%s" must implement %s.',
                    $id,
                    ReadModelMaintenance::class,
                ));
            }
            $validated[$id] = $model;
        }

        $this->models = $validated;
    }

    /**
     * Give each registered model one turn in registration order. A single model uses its own
     * default limit. A shared pass limits each model unless the caller supplies another limit.
     *
     * @return array<string, MaintenanceResult>
     */
    public function run(string $workerId, ?int $maxStepsPerModel = null): array
    {
        if (null !== $maxStepsPerModel && $maxStepsPerModel < 1) {
            throw new \InvalidArgumentException('The maintenance step limit per read model must be positive.');
        }
        if (count($this->models) > 1) {
            $maxStepsPerModel ??= self::SHARED_MAX_STEPS;
        }

        $results = [];
        foreach ($this->models as $id => $model) {
            $results[$id] = $model->run($workerId, $maxStepsPerModel);
        }

        return $results;
    }
}
