<?php

declare(strict_types=1);

namespace Ultra\Projection;

final readonly class ProjectionRebuilder
{
    public function __construct(
        private ProjectionRefresh $refresh,
    ) {}

    public function catchUp(ProjectionRuntime $runtime, int $batchSize = 100): int
    {
        return $this->refresh->rebuild($runtime, $batchSize, false);
    }

    public function activate(ProjectionRuntime $runtime, int $batchSize = 100): int
    {
        return $this->refresh->rebuild($runtime, $batchSize, true);
    }
}
