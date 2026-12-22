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

    /** @return list<string> Instance identifiers in declaration order, empty for the global instance. */
    public function instanceParts(): array
    {
        return IdentifierParts::decode($this->key);
    }

    /** @return non-empty-list<non-empty-list<string>> Composite scopes in declaration order. */
    public function scopeParts(): array
    {
        return array_map(static fn(ScopeCursor $entry): array => $entry->parts(), $this->scopes);
    }

    /** @return non-empty-list<string> */
    public function identifiers(): array
    {
        return array_map(static fn(ScopeCursor $entry): string => $entry->scope, $this->scopes);
    }
}
