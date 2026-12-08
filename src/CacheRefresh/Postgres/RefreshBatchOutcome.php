<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh_Postgres;

/** @internal */
enum RefreshBatchOutcome
{
    case Attempted;
    case Idle;
    case StaleSelection;
}
