<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal Execute a page, or drain all remaining pages during exclusive activation. */
final class RefreshTraversal
{
    public static function run(
        RefreshWork $handler,
        string $key,
        ?string $cursor,
        bool $drain,
        bool $anotherPass,
    ): RefreshProgress {
        do {
            $progress = $handler->refresh($key, $cursor);
            $cursor = $progress->cursor;
            if ($progress->more && $drain) {
                continue;
            }
            if (!$anotherPass) {
                return $progress;
            }
            $anotherPass = false;
        } while (true);
    }
}
