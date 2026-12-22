<?php

declare(strict_types=1);

namespace Ultra\MappedTable;

/** @internal Which writes may share a SQL statement within a flush phase. All modes preserve order per key. */
enum StatementGrouping
{
    case Individual;
    case Consecutive;
    case Independent;
}
