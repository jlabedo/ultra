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
        $this->key = IdentifierParts::encode($key);
    }

    public string $key;

    /** @param list<string> $key */
    public static function traversal(array $key = []): self
    {
        return new self($key, null);
    }

    /**
     * @param list<string> $key
     * @param string|non-empty-list<string> $scope
     */
    public static function scope(array $key, string|array $scope): self
    {
        return new self($key, IdentifierParts::scope($scope));
    }
}
