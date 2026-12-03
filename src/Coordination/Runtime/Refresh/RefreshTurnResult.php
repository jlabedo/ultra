<?php

declare(strict_types=1);

namespace Ultra\Coordination\Refresh;

final readonly class RefreshTurnResult
{
    /** @param int $publishedSteps The number of committed steps, including partial steps. */
    public function __construct(
        public int $publishedSteps,
        public RefreshStopReason $stopReason,
    ) {}
}
