<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

/** Dispatch a source mutation inside its caller's transaction. */
final readonly class SourceChange
{
    public function __construct(
        private CacheRefresh $cache,
    ) {}

    /**
     * @param array<array-key, array{id:string, signature:?string, tags:list<?string>}> $changes Keyed by work key.
     * @param callable(string): void $applyLive Applies this transaction's source payload.
     */
    public function apply(string $family, array $changes, callable $persist, callable $applyLive): void
    {
        $targets = [];
        foreach ($changes as $key => $change) {
            $targets[$key] = $change + ['family' => $family, 'key' => (string) $key];
        }
        $this->applyGrouped($targets, $persist, $applyLive);
    }

    /**
     * @param array<array-key, array{family:string,key:string,id:string,signature:?string,tags:list<?string>}> $changes
     * @param callable(string): void $applyLive Receives the caller's change index.
     */
    public function applyGrouped(array $changes, callable $persist, callable $applyLive): void
    {
        if ([] === $changes) {
            $persist();
            return;
        }
        ksort($changes, SORT_STRING);
        $works = [];
        foreach ($this->cache->works(
            array_values(array_unique(array_column($changes, 'family'))),
            array_values(array_unique(array_column($changes, 'key'))),
        ) as $work) {
            $works[$work['family']][$work['work_key']] = $work;
        }
        $building = [];
        $live = [];
        foreach ($changes as $index => $change) {
            $key = $change['key'];
            $family = $change['family'];
            $work = $works[$family][$key] ?? null;
            if (null === $work) {
                if ($this->cache->activate($change['id'], $family, $key, $change['signature'])) {
                    // Registration schedules the initial traversal. Preserve tagged corrections too.
                    $change['tags'] = array_filter($change['tags'], static fn(?string $tag): bool => null !== $tag);
                }
                $work = $this->cache->works($family, [$key])[0];
            }
            if ($work['id'] !== $change['id'] || $work['signature'] !== $change['signature']) {
                throw new \LogicException('Writer has an incompatible refresh definition for "' . $key . '".');
            }
            if ('live' === $work['phase']) {
                $live[] = (string) $index;
                continue;
            }
            foreach ($change['tags'] as $tag) {
                $building[] = ['work' => $work['id'], 'tag' => $tag];
            }
        }
        $persist();
        foreach ($live as $key) {
            $applyLive($key);
        }
        $this->cache->invalidateInTransaction($building);
    }
}
