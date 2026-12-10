<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\Checkpoint;

/** @internal Ranges are stored in the order in which the next page should visit them.
 * @phpstan-type Part array{int,int,?string}
 */
final class SegmentCursor
{
    /** @param list<Part> $parts */
    public static function checkpointFor(array $parts, int $bucket): Checkpoint
    {
        foreach ($parts as [$from, $to, $position]) {
            if ($from <= $bucket && $bucket <= $to) {
                return null === $position ? Checkpoint::beginning() : Checkpoint::deserialize($position);
            }
        }
        throw new \LogicException('The cursor does not cover the partition bucket.');
    }

    /** @return non-empty-list<Part> */
    public static function parts(?string $cursor, int $from = 0, int $to = 255): array
    {
        if (null !== $cursor && str_starts_with($cursor, '[')) {
            $decoded = json_decode($cursor, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || [] === $decoded || !array_is_list($decoded)) {
                throw new \UnexpectedValueException('Expected a non-empty projection cursor.');
            }
            $parts = [];
            foreach ($decoded as $part) {
                if (
                    !is_array($part)
                    || !array_is_list($part)
                    || 3 !== count($part)
                    || !is_int($part[0])
                    || !is_int($part[1])
                    || $part[0] < 0
                    || $part[0] > $part[1]
                    || $part[1] > 255
                    || null !== $part[2] && !is_string($part[2])
                ) {
                    throw new \UnexpectedValueException('Invalid range in projection cursor.');
                }
                $parts[] = [$part[0], $part[1], $part[2]];
            }
            return $parts;
        }
        // The original full-range cursor is the serialized EventStore checkpoint.
        return [[$from, $to, $cursor]];
    }

    /** @param list<Part> $parts */
    public static function encode(array $parts): ?string
    {
        if ([] === $parts) {
            throw new \LogicException('A segment must retain at least one range.');
        }
        $merged = [];
        foreach ($parts as [$from, $to, $checkpoint]) {
            $last = array_key_last($merged);
            if (null !== $last && ($merged[$last][1] + 1) === $from && $merged[$last][2] === $checkpoint) {
                $merged[$last][1] = $to;
            } else {
                $merged[] = [$from, $to, $checkpoint];
            }
        }
        if (1 === count($merged) && 0 === $merged[0][0] && 255 === $merged[0][1]) {
            return $merged[0][2];
        }
        return json_encode($merged, JSON_THROW_ON_ERROR);
    }

    public static function slice(?string $cursor, int $from, int $to): ?string
    {
        $parts = [];
        foreach (self::parts($cursor) as [$left, $right, $checkpoint]) {
            if ($left > $to || $right < $from) {
                continue;
            }

            $parts[] = [max($from, $left), min($to, $right), $checkpoint];
        }
        if ([] === $parts) {
            throw new \LogicException('The cursor does not cover the requested segment.');
        }
        return self::encode($parts);
    }
}
