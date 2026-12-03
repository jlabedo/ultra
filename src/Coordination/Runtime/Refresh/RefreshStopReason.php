<?php

declare(strict_types=1);

namespace Ultra\Coordination\Refresh;

enum RefreshStopReason
{
    /** The worker observed no pending key. */
    case Idle;

    /** Another publication invalidated the prepared step. */
    case Conflict;

    /** The worker published the requested number of steps and made no further observation. */
    case StepLimit;

    /** The discovery window may leave pending channels for another pass. */
    case MoreChannels;
}
