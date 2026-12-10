<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\CacheRefresh\CacheRefresh;
use Ultra\EventStore\BucketHasher;

/** @internal Layout changes require the exclusive family lock through commit. */
final readonly class ProjectionSegments
{
    public const string FULL_RANGE = '0-255';

    public function __construct(
        private CacheRefresh $cache,
    ) {}

    /** @return array{int,int} */
    public static function range(string $workKey): array
    {
        if (
            1 !== preg_match('/^(\d{1,3})-(\d{1,3})$/D', $workKey, $match)
            || (int) $match[1] > (int) $match[2]
            || (int) $match[2] > 255
        ) {
            throw new \UnexpectedValueException('Invalid projection segment key: ' . $workKey);
        }
        return [(int) $match[1], (int) $match[2]];
    }

    /** @param list<string> $families
     * @return array<array-key,list<array{id:string,from:int,to:int}>>
     */
    public function resolve(array $families): array
    {
        $segments = [];
        foreach ($this->cache->routingWorks($families) as $work) {
            $family = $work['family'];
            [$from, $to] = self::range($work['work_key']);
            $segments[$family][] = ['id' => $work['id'], 'from' => $from, 'to' => $to];
        }
        return $segments;
    }

    public function split(string $family, int $start, int $end): void
    {
        foreach ($this->resolve([$family])[$family] as ['id' => $id, 'from' => $from, 'to' => $to]) {
            if ($from !== $start || $to !== $end || $from === $to) {
                continue;
            }
            $mid = intdiv($from + $to, 2);
            $next = $mid + 1;
            $this->cache->replace(
                $family,
                [$id],
                static function (array $cursors) use ($from, $mid, $next, $to): array {
                    $cursor = array_values($cursors)[0];
                    return [
                        "{$from}-{$mid}" => SegmentCursor::slice($cursor, $from, $mid),
                        "{$next}-{$to}" => SegmentCursor::slice($cursor, $next, $to),
                    ];
                },
                self::successorForTag(...),
            );
            return;
        }
        throw new \InvalidArgumentException(
            'Split requires the exact range of a segment containing at least two buckets.',
        );
    }

    public function merge(string $family, int $from, int $to): void
    {
        $segments = $this->resolve([$family])[$family];
        usort($segments, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);
        $next = $from;
        $ids = [];
        foreach ($segments as $segment) {
            if ($segment['from'] !== $next || $segment['to'] > $to) {
                continue;
            }

            $ids[] = $segment['id'];
            $next = $segment['to'] + 1;
        }
        if (count($ids) < 2 || $next !== ($to + 1)) {
            throw new \InvalidArgumentException(
                'Merge requires at least two adjacent segments exactly covering the range.',
            );
        }
        $this->cache->replace(
            $family,
            $ids,
            static function (array $cursors) use ($from, $to): array {
                $parts = [];
                foreach ($cursors as $cursor) {
                    array_push($parts, ...SegmentCursor::parts($cursor));
                }
                usort($parts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
                return ["{$from}-{$to}" => SegmentCursor::encode($parts)];
            },
            self::successorForTag(...),
        );
    }

    /** @param list<string> $keys */
    private static function successorForTag(string $tag, array $keys): string
    {
        $bucket = BucketHasher::bucketFor($tag);
        foreach ($keys as $key) {
            [$from, $to] = self::range($key);
            if ($from <= $bucket && $bucket <= $to) {
                return $key;
            }
        }
        throw new \LogicException('No successor segment covers the partition tag.');
    }
}
