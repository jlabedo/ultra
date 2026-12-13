<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class RefreshTarget
{
    /** @param array<array-key, mixed> $key */
    private function __construct(
        array $key,
        public ?string $scope,
    ) {
        if (!array_is_list($key) || !array_all($key, static fn(mixed $id): bool => is_string($id))) {
            throw new \InvalidArgumentException('A cache key must be an ordered list of strings.');
        }
        $this->key = json_encode($key, JSON_THROW_ON_ERROR);
    }

    public string $key;

    /** @param list<string> $key */
    public static function traversal(array $key = []): self
    {
        return new self($key, null);
    }

    /** @param list<string> $key */
    public static function scope(array $key, string $scope): self
    {
        return new self($key, $scope);
    }
}
