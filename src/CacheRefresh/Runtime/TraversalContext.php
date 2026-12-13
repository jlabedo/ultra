<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class TraversalContext
{
    /**
     * @internal
     * @param \Closure(non-empty-list<string>): non-empty-list<ScopeCursor> $lock
     */
    public function __construct(
        public string $key,
        public ?string $cursor,
        private \Closure $lock,
    ) {}

    /**
     * @param non-empty-list<string> $scopes
     * @return non-empty-list<ScopeCursor>
     */
    public function lockScopes(array $scopes): array
    {
        return ($this->lock)($scopes);
    }
}
