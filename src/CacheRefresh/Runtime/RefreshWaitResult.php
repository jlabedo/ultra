<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

enum RefreshWaitResult
{
    case Reached;
    case TimedOut;
    case Unknown;
}
