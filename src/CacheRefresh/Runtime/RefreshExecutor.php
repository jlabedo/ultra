<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** Executes a single calculation inside the producer's or worker's transaction. */
final readonly class RefreshExecutor
{
    public function __construct(
        private CacheRefresh $cache,
        public RefreshInstance $instance,
        private TargetedRefresh|Traversal $handler,
    ) {}

    /**
     * @param non-empty-list<string> $scopes
     * @return bool Whether the caller should schedule a traversal.
     */
    public function refreshScopes(array $scopes, ?string $cursor): bool
    {
        $this->cache->lockTags($this->locks($scopes));
        return $this->applyScopes($scopes, $cursor, $this->cache->tagCursors($this->instance->id, $scopes));
    }

    /**
     * For producers that must take all scope locks before writing their source.
     * @param non-empty-list<string> $scopes
     * @return list<array{work: string, tag: string}>
     */
    public function locks(array $scopes): array
    {
        return array_map(fn(string $scope): array => [
            'work' => $this->instance->id,
            'tag' => $scope,
        ], $scopes);
    }

    /**
     * The caller holds the locks returned by locks() until commit.
     * @param non-empty-list<string> $scopes
     */
    public function refreshLockedScopes(array $scopes): bool
    {
        [$cursor, $local] = $this->cache->loadCursors($this->instance->id, $scopes);
        return $this->applyScopes($scopes, $cursor, $local);
    }

    /** @param non-empty-list<string> $scopes
     * @param array<array-key, string> $local
     */
    private function applyScopes(array $scopes, ?string $cursor, array $local): bool
    {
        $handler = $this->handler;
        if (!$handler instanceof TargetedRefresh) {
            throw new \LogicException('The family does not support targeted refresh: ' . $this->instance->family);
        }
        $locked = [];
        $entries = self::entries($scopes, $locked, $local);
        $batch = new ScopeBatch($this->instance->key, $cursor, $entries);
        $result = $this->cache->pending()->producing(
            $this->instance->family,
            static fn() => $handler->refreshScopes($batch),
            materialize: true,
        );
        if ($result->scheduleTraversal && !$this->handler instanceof Traversal) {
            throw new \LogicException('Cannot schedule a traversal for a targeted-only family: '
            . $this->instance->family);
        }
        $this->save($locked, $result->updates);
        return $result->scheduleTraversal;
    }

    public function traverse(?string $cursor): TraversalResult
    {
        $handler = $this->handler;
        if (!$handler instanceof Traversal) {
            throw new \LogicException('The family does not support traversal: ' . $this->instance->family);
        }
        $locked = [];
        $pass = new TraversalContext($this->instance->key, $cursor, function (array $scopes) use (&$locked): array {
            $this->cache->lockTags($this->locks($scopes));
            return self::entries($scopes, $locked, $this->cache->tagCursors($this->instance->id, $scopes));
        });
        $result = $this->cache->pending()->producing(
            $this->instance->family,
            static fn() => $handler->traverse($pass),
            materialize: true,
        );
        $this->save($locked, $result->updates);
        return $result;
    }

    /**
     * @param non-empty-list<string> $scopes
     * @param array<array-key, bool> $locked
     * @param array<array-key, string> $cursors
     * @return non-empty-list<ScopeCursor>
     */
    private static function entries(array $scopes, array &$locked, array $cursors): array
    {
        $scopes = array_values(array_unique($scopes));
        $locked += array_fill_keys($scopes, true);
        return array_map(static fn(string $id): ScopeCursor => new ScopeCursor($id, $cursors[$id] ?? null), $scopes);
    }

    /**
     * @param array<array-key, bool> $locked
     * @param list<ScopeCursor> $updates
     */
    private function save(array $locked, array $updates): void
    {
        $changes = [];
        foreach ($updates as $update) {
            $tag = $update->scope;
            if (!isset($locked[$tag])) {
                throw new \LogicException('Cannot update an unlocked scope.');
            }
            if (array_key_exists($tag, $changes)) {
                throw new \LogicException('Duplicate cursor update for the same scope.');
            }
            $changes[$tag] = $update->cursor;
        }
        $this->cache->saveTagCursors($this->instance->id, $changes);
    }
}
