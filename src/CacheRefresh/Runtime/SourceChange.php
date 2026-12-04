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
        ksort($changes, SORT_STRING);
        $works = array_column(
            $this->cache->works($family, array_map(strval(...), array_keys($changes))),
            null,
            'work_key',
        );
        $building = [];
        $live = [];
        foreach ($changes as $key => $change) {
            $work = $works[$key] ?? null;
            if (null === $work) {
                if ($this->cache->activate($change['id'], $family, (string) $key, $change['signature'])) {
                    // Registration schedules the initial traversal. Preserve tagged corrections too.
                    $change['tags'] = array_filter($change['tags'], static fn(?string $tag): bool => null !== $tag);
                }
                $work = $this->cache->works($family, [(string) $key])[0];
            }
            if ($work['id'] !== $change['id'] || $work['signature'] !== $change['signature']) {
                throw new \LogicException('Writer has an incompatible refresh definition for "' . $key . '".');
            }
            if ('live' === $work['phase']) {
                $live[] = (string) $key;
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
        $this->cache->invalidate($building);
    }
}
