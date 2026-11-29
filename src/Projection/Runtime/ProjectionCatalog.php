<?php

declare(strict_types=1);

namespace Ultra\Projection;

final class ProjectionCatalog
{
    /** @var array<array-key, ProjectionRuntime|\Closure(): ProjectionRuntime> */
    private array $runtimes = [];

    /** @var array<array-key, ProjectionDefinition> */
    private array $definitions = [];

    /** @var list<ProjectionDefinition> Ordered by ID for transaction-scoped activation barriers. */
    private array $synchronousDefinitions = [];

    private ?ProjectionExecutionFilter $filter = null;

    public function __construct(ProjectionRuntime ...$runtimes)
    {
        foreach ($runtimes as $runtime) {
            $this->add($runtime);
        }
    }

    /**
     * @internal Uses the metadata and persistence ownership validated at container compilation.
     * @param array<array-key, ProjectionDefinition> $definitions
     * @param array<array-key, \Closure(): ProjectionRuntime> $runtimes
     */
    public static function fromCompiled(array $definitions, array $runtimes, ?ProjectionExecutionFilter $filter): self
    {
        $catalog = new self();
        $catalog->definitions = $definitions;
        $catalog->runtimes = $runtimes;
        $catalog->filter = $filter;
        $catalog->sortSynchronousDefinitions();

        return $catalog;
    }

    public function add(ProjectionRuntime $runtime): void
    {
        $this->assertExclusivePersistence($runtime);
        $id = $runtime->projectionId();
        $this->runtimes[$id] = $runtime;
        $this->definitions[$id] = $runtime->definition();
        $this->sortSynchronousDefinitions();
    }

    /**
     * @internal
     * @return list<ProjectionDefinition>
     */
    public function enabledDefinitions(bool $synchronousOnly = false): array
    {
        $definitions = $synchronousOnly ? $this->synchronousDefinitions : $this->definitions();
        if (null === $this->filter) {
            return $definitions;
        }

        return array_values(array_filter($definitions, fn(ProjectionDefinition $definition): bool => $this->isEnabled($definition->projectionId)));
    }

    /** @internal */
    public function isEnabled(string $projectionId): bool
    {
        return $this->filter?->isEnabled($projectionId) ?? true;
    }

    public function runtime(string $projectionId): ProjectionRuntime
    {
        $runtime = $this->runtimes[$projectionId] ?? throw new \InvalidArgumentException(sprintf(
            'Unknown projection "%s".',
            $projectionId,
        ));

        if ($runtime instanceof \Closure) {
            $runtime = $runtime();
            $this->assertExclusivePersistence($runtime);
            $this->runtimes[$projectionId] = $runtime;
        }

        return $runtime;
    }

    public function definition(string $projectionId): ProjectionDefinition
    {
        return (
            $this->definitions[$projectionId] ?? throw new \InvalidArgumentException(sprintf(
                'Unknown projection "%s".',
                $projectionId,
            ))
        );
    }

    /** @return list<ProjectionDefinition> */
    public function definitions(): array
    {
        return array_values($this->definitions);
    }

    /** @return list<ProjectionRuntime> */
    public function runtimes(): array
    {
        $runtimes = [];
        foreach (array_keys($this->runtimes) as $id) {
            $runtimes[] = $this->runtime((string) $id);
        }

        return $runtimes;
    }

    private function assertExclusivePersistence(ProjectionRuntime $runtime): void
    {
        foreach ($this->runtimes as $registered) {
            if (!$registered instanceof ProjectionRuntime || $registered->projectionId() === $runtime->projectionId()) {
                continue;
            }
            foreach ($registered->persistenceParticipants() as $existing) {
                foreach ($runtime->persistenceParticipants() as $participant) {
                    if ($existing === $participant) {
                        throw new \LogicException('Projection persistence participants must have a single owner.');
                    }
                }
            }
        }
    }

    private function sortSynchronousDefinitions(): void
    {
        $synchronous = array_filter(
            $this->definitions,
            static fn(ProjectionDefinition $definition): bool => ProjectionMode::Synchronous === $definition->mode,
        );
        ksort($synchronous, SORT_STRING);
        $this->synchronousDefinitions = array_values($synchronous);
    }
}
