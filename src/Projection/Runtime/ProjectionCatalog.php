<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Psr\Container\ContainerInterface;

final class ProjectionCatalog
{
    /** @var array<array-key, ProjectionRuntime> */
    private array $runtimes = [];

    /** @var array<array-key, true> Projection IDs in registration order. */
    private array $ids = [];

    /** @var array<array-key, ProjectionDefinition> */
    private array $definitions = [];

    /** @var array<array-key, array<array-key, string>> Partition dimension by event type and projection ID. */
    private array $routes = [];

    private ?ContainerInterface $definitionLocator = null;
    private ?ContainerInterface $runtimeLocator = null;
    private ?ProjectionExecutionFilter $filter = null;

    public function __construct(ProjectionRuntime ...$runtimes)
    {
        foreach ($runtimes as $runtime) {
            $this->add($runtime);
        }
    }

    /**
     * @internal Uses the metadata validated at container compilation.
     * @param array<array-key, true> $ids
     * @param array<array-key, array<array-key, string>> $routes
     */
    public static function fromCompiled(
        array $ids,
        array $routes,
        ContainerInterface $definitionLocator,
        ContainerInterface $runtimeLocator,
        ?ProjectionExecutionFilter $filter,
    ): self {
        $catalog = new self();
        $catalog->ids = $ids;
        $catalog->routes = $routes;
        $catalog->definitionLocator = $definitionLocator;
        $catalog->runtimeLocator = $runtimeLocator;
        $catalog->filter = $filter;

        return $catalog;
    }

    public function add(ProjectionRuntime $runtime): void
    {
        $id = $runtime->projectionId();
        if (isset($this->ids[$id])) {
            foreach ($this->definition($id)->handledEventTypes() as $type) {
                unset($this->routes[$type][$id]);
            }
        }

        $definition = $runtime->definition();
        $this->ids[$id] = true;
        $this->runtimes[$id] = $runtime;
        $this->definitions[$id] = $definition;
        foreach ($definition->handledEventTypes() as $type) {
            $this->routes[$type][$id] = $definition->partitionDimension;
        }
    }

    /**
     * @internal
     * @return array<array-key, string> Partition dimension by projection ID.
     */
    public function routesFor(string $eventType): array
    {
        return $this->routes[$eventType] ?? [];
    }

    /** @internal */
    public function isEnabled(string $projectionId): bool
    {
        return $this->filter?->isEnabled($projectionId) ?? true;
    }

    public function runtime(string $projectionId): ProjectionRuntime
    {
        return $this->runtimes[$projectionId] ??= $this->resolve(
            $projectionId,
            $this->runtimeLocator,
            ProjectionRuntime::class,
        );
    }

    public function definition(string $projectionId): ProjectionDefinition
    {
        return $this->definitions[$projectionId] ??= $this->resolve(
            $projectionId,
            $this->definitionLocator,
            ProjectionDefinition::class,
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function resolve(string $id, ?ContainerInterface $locator, string $class): object
    {
        if (!isset($this->ids[$id])) {
            throw new \InvalidArgumentException(sprintf('Unknown projection "%s".', $id));
        }

        $service = $locator?->get($id);
        if (!$service instanceof $class) {
            throw new \LogicException(sprintf('Expected %s for projection "%s".', $class, $id));
        }

        return $service;
    }

    /** @return list<ProjectionDefinition> */
    public function definitions(bool $enabledOnly = false): array
    {
        $definitions = [];
        foreach ($this->ids as $id => $_) {
            if ($enabledOnly && null !== $this->filter && !$this->filter->isEnabled((string) $id)) {
                continue;
            }
            $definitions[] = $this->definitions[$id] ?? $this->definition((string) $id);
        }

        return $definitions;
    }

    /** @return list<ProjectionRuntime> */
    public function runtimes(): array
    {
        $runtimes = [];
        foreach ($this->ids as $id => $_) {
            $runtimes[] = $this->runtime((string) $id);
        }

        return $runtimes;
    }
}
