<?php

declare(strict_types=1);

namespace Ultra\Coordination\Maintenance;

enum MaintenanceResult
{
    /** The pass performed maintenance work. */
    case Progressed;

    /** The pass found no work to perform. */
    case Idle;

    /** The pass made no progress and could not establish that work is idle. */
    case Retry;
}
