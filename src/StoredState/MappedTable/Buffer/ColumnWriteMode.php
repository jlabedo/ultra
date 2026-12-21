<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

/** @internal How column edits participate in the current row operation. */
enum ColumnWriteMode
{
    case NORMAL;
    case IF_PRESENT;
    case INSERT_DEFAULTS;
    case SKIP_DEFAULTS;
}
