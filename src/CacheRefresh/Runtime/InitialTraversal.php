<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** @internal Shared by both workers. Backed values are persisted in cache_refresh_work. */
enum InitialTraversal: string
{
    case Unstarted = 'new';
    case Coalescing = 'pending';
    case DeferringCorrections = 'running';
    case BatchStarted = 'started';
    case Completed = 'done';

    public function awaitsFirstBatch(): bool
    {
        return self::Unstarted === $this || self::Coalescing === $this;
    }

    /** Only the opt-in initial traversal takes priority over targeted corrections. */
    public function defersCorrections(): bool
    {
        return self::Coalescing === $this || self::DeferringCorrections === $this;
    }

    public function start(): self
    {
        return match ($this) {
            self::Coalescing => self::DeferringCorrections,
            self::Unstarted => self::BatchStarted,
            default => $this,
        };
    }
}
