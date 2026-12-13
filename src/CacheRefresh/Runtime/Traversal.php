<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

interface Traversal
{
    /** Advance one page in the current transaction. */
    public function traverse(TraversalContext $pass): TraversalResult;
}
