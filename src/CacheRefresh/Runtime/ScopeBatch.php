<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class ScopeBatch
{
    /** @param non-empty-list<ScopeCursor> $scopes */
    public function __construct(
        public string $key,
        public ?string $globalCursor,
        public array $scopes,
    ) {}

    /** @return non-empty-list<string> */
    public function identifiers(): array
    {
        return array_map(static fn(ScopeCursor $entry): string => $entry->scope, $this->scopes);
    }
}
