<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class ScopeCursor
{
    public function __construct(
        public string $scope,
        public ?string $cursor,
    ) {}

    /** @return non-empty-list<string> Components of a composite scope. */
    public function parts(): array
    {
        $parts = IdentifierParts::decode($this->scope);
        if ([] === $parts) {
            throw new \UnexpectedValueException('Expected a non-empty composite scope.');
        }
        return $parts;
    }

    public function withCursor(?string $cursor): self
    {
        return new self($this->scope, $cursor);
    }
}
