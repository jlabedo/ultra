<?php

declare(strict_types=1);

namespace Ultra\Coordination\InMemory;

use Ultra\Coordination\Tracking\DirtyKeyTracker;
use Ultra\Coordination\Tracking\PendingKey;
use Ultra\InMemory\InMemoryArray;
use Ultra\InMemory\InMemoryStorage;

final class InMemoryDirtyKeyTracker implements DirtyKeyTracker
{
    /** @var InMemoryArray<array<array-key, array<array-key, int>>> */
    private readonly InMemoryArray $rows;

    public function __construct(?InMemoryStorage $storage = null, string $name = 'default')
    {
        /** @var array<array-key, array<array-key, int>> $rows */
        $rows = [];
        $this->rows = $storage?->array(self::class . ':' . $name, $rows) ?? new InMemoryArray($rows);
    }

    public function bump(string $channel, string $key): void
    {
        $this->rows->values[$channel][$key] = ($this->rows->values[$channel][$key] ?? 0) + 1;
    }

    public function bumpMany(array $keys): void
    {
        $seen = [];
        foreach ($keys as ['channel' => $channel, 'key' => $key]) {
            if (isset($seen[$channel][$key])) {
                continue;
            }
            $this->bump($channel, $key);
            $seen[$channel][$key] = true;
        }
    }

    public function pending(int $limit = 256): array
    {
        $all = [];
        foreach (array_keys($this->rows->values) as $channel) {
            array_push($all, ...$this->pendingForChannel((string) $channel, PHP_INT_MAX));
        }

        usort($all, static function (PendingKey $a, PendingKey $b): int {
            $counterOrder = $b->counter <=> $a->counter;
            if (0 !== $counterOrder) {
                return $counterOrder;
            }
            $channelOrder = $a->channel <=> $b->channel;
            if (0 !== $channelOrder) {
                return $channelOrder;
            }

            return $a->key <=> $b->key;
        });

        return array_slice($all, 0, $limit);
    }

    public function pendingChannels(?string $after = null, int $limit = 256): array
    {
        if ($limit < 1) {
            return [];
        }

        $channels = [];
        foreach ($this->rows->values as $channel => $keys) {
            $channel = (string) $channel;
            if (null !== $after && strcmp($channel, $after) <= 0) {
                continue;
            }
            if (array_any($keys, static fn(int $counter): bool => $counter > 0)) {
                $channels[] = $channel;
            }
        }
        sort($channels, SORT_STRING);

        return array_slice($channels, 0, $limit);
    }

    public function pendingForChannel(string $channel, int $limit = 256): array
    {
        $pending = [];
        foreach ($this->rows->values[$channel] ?? [] as $key => $counter) {
            if ($counter <= 0) {
                continue;
            }
            $pending[] = new PendingKey($channel, (string) $key, $counter);
        }

        usort($pending, static function (PendingKey $a, PendingKey $b): int {
            $counterOrder = $b->counter <=> $a->counter;
            if (0 !== $counterOrder) {
                return $counterOrder;
            }

            return $a->key <=> $b->key;
        });

        return array_slice($pending, 0, $limit);
    }

    public function drainSeen(string $channel, array $seen): int
    {
        $drained = 0;
        foreach ($seen as $key => $seenCounter) {
            $current = $this->rows->values[$channel][(string) $key] ?? 0;
            if ($current <= 0 || $seenCounter <= 0) {
                continue;
            }
            $this->rows->values[$channel][(string) $key] = max(0, $current - $seenCounter);
            ++$drained;
        }

        return $drained;
    }
}
