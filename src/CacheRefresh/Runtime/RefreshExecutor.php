<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** Executes a single calculation inside the producer's or worker's transaction. */
final readonly class RefreshExecutor
{
    public function __construct(
        private CacheRefresh $cache,
        private string $family,
        private string $key,
        private TargetedRefresh|Traversal $handler,
    ) {}

    /**
     * @param non-empty-list<string> $scopes
     * @return bool Whether the caller should schedule a traversal.
     */
    public function refreshScopes(array $scopes, ?string $cursor): bool
    {
        $this->cache->lockTags($this->locks($scopes));
        return $this->refreshLockedScopes($scopes, $cursor);
    }

    /**
     * For producers that must take all scope locks before writing their source.
     * @param non-empty-list<string> $scopes
     * @return list<array{family: string, tag: string}>
     */
    public function locks(array $scopes): array
    {
        return array_map(fn(string $scope): array => [
            'family' => $this->family,
            'tag' => $this->tag($scope),
        ], $scopes);
    }

    /**
     * The caller holds the locks returned by locks() until commit.
     * @param non-empty-list<string> $scopes
     */
    public function refreshLockedScopes(array $scopes, ?string $cursor): bool
    {
        $handler = $this->handler;
        if (!$handler instanceof TargetedRefresh) {
            throw new \LogicException('The family does not support targeted refresh: ' . $this->family);
        }
        $locked = [];
        $entries = $this->load($scopes, $locked);
        $batch = new ScopeBatch($this->key, $cursor, $entries);
        $result = $this->cache->pending()->producing(
            $this->family,
            static fn() => $handler->refreshScopes($batch),
            materialize: true,
        );
        if ($result->scheduleTraversal && !$this->handler instanceof Traversal) {
            throw new \LogicException('Cannot schedule a traversal for a targeted-only family: ' . $this->family);
        }
        $this->save($locked, $result->updates);
        return $result->scheduleTraversal;
    }

    public function traverse(?string $cursor): TraversalResult
    {
        $handler = $this->handler;
        if (!$handler instanceof Traversal) {
            throw new \LogicException('The family does not support traversal: ' . $this->family);
        }
        $locked = [];
        $pass = new TraversalContext($this->key, $cursor, function (array $scopes) use (&$locked): array {
            $this->cache->lockTags($this->locks($scopes));
            return $this->load($scopes, $locked);
        });
        $result = $this->cache->pending()->producing(
            $this->family,
            static fn() => $handler->traverse($pass),
            materialize: true,
        );
        $this->save($locked, $result->updates);
        return $result;
    }

    private function tag(string $scope): string
    {
        return (
            $this->handler instanceof FamilyWideScopes ? $scope : json_encode([$this->key, $scope], JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param non-empty-list<string> $scopes
     * @param array<array-key, string> $locked
     * @return non-empty-list<ScopeCursor>
     */
    private function load(array $scopes, array &$locked): array
    {
        /** @var array<array-key, string> $tags */
        $tags = [];
        foreach ($scopes as $scope) {
            $tags[$scope] = $this->tag($scope);
        }
        $locked += $tags;
        $cursors = $this->cache->tagCursors($this->family, array_values($tags));
        $entries = [];
        foreach ($tags as $scope => $tag) {
            $entries[] = new ScopeCursor((string) $scope, $cursors[$tag] ?? null);
        }
        return $entries;
    }

    /**
     * @param array<array-key, string> $locked
     * @param list<ScopeCursor> $updates
     */
    private function save(array $locked, array $updates): void
    {
        $changes = [];
        foreach ($updates as $update) {
            $tag = $locked[$update->scope] ?? throw new \LogicException('Cannot update an unlocked scope.');
            if (array_key_exists($tag, $changes)) {
                throw new \LogicException('Duplicate cursor update for the same scope.');
            }
            $changes[$tag] = $update->cursor;
        }
        $this->cache->saveTagCursors($this->family, $changes);
    }
}
