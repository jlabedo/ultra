<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Buffer;

/** @internal How column edits participate in the current row operation. */
enum ColumnWriteMode
{
    case NONE;
    case CREATE;
    case UPDATE;
    case BOTH;
}
