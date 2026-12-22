<?php

declare(strict_types=1);

namespace Ultra\MappedTable\Plan;

use Ultra\Schema\Codec\IntegerCodec;

/**
 * @internal For any starting value all partial sums fit the column exactly when
 * both extreme sums fit. Keep these extrema even if the final delta is zero.
 */
final readonly class IncrementRange
{
    private function __construct(
        public int $total,
        private int $low,
        private int $high,
    ) {}

    public static function of(int $delta): self
    {
        return new self($delta, min(0, $delta), max(0, $delta));
    }

    /** Monotone changes only need the net delta. An unrepresentable total keeps separate writes. */
    public static function combine(int|self $prior, int $delta): int|self|null
    {
        if (is_int($prior)) {
            if ($prior < 0 === $delta < 0) {
                try {
                    return IntegerCodec::add($prior, $delta);
                } catch (\OverflowException) {
                    return null;
                }
            }
            $prior = self::of($prior);
        }

        $range = $prior->then($delta);
        return $range?->singleDelta() ?? $range;
    }

    /** Return null if a jump between extrema cannot be represented by one bigint. */
    public function then(int $delta): ?self
    {
        try {
            $total = IntegerCodec::add($this->total, $delta);
        } catch (\OverflowException) {
            return null;
        }
        $low = min($this->low, $total);
        $high = max($this->high, $total);
        if ($low < ($high - PHP_INT_MAX)) {
            return null;
        }

        return new self($total, $low, $high);
    }

    public function singleDelta(): ?int
    {
        return $this->low === min(0, $this->total) && $this->high === max(0, $this->total) ? $this->total : null;
    }

    /** @return non-empty-list<int> Visit both extremes and finish at the final sum in at most three additions. */
    public function deltas(): array
    {
        if (null !== $this->singleDelta()) {
            return [$this->total];
        }
        [$first, $second] = $this->total < 0 ? [$this->high, $this->low] : [$this->low, $this->high];
        $deltas = 0 === $first ? [] : [$first];
        $deltas[] = $second - $first;
        if ($second !== $this->total) {
            $deltas[] = $this->total - $second;
        }

        return $deltas;
    }
}
