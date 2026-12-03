<?php

declare(strict_types=1);

namespace Ultra\Coordination\Refresh;

use Ultra\Coordination\Tracking\PendingKey;

interface RefreshHandler
{
    /** Read current source state and prepare an atomic write for the observed marker. */
    public function prepare(PendingKey $marker): RefreshStep;
}
