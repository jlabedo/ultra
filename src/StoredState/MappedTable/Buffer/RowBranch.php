<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

/** @internal Result of the batch for one possible initial state of a row. */
enum RowBranch
{
    case ABSENT;
    case ORIGINAL;
    case UPDATED;
    case CREATED;
    case CONFLICT;
}
