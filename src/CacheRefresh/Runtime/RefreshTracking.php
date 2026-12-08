<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final class RefreshTracking
{
    /** @var array<string, non-empty-list<string>> */
    private array $captures = [];

    /** @var array<string, true> */
    private array $recorded = [];

    /**
     * @internal Constructed by the CacheRefresh backend.
     * @param \Closure(string): (?array{expected: list<string>, pending: list<string>}) $status
     * @param \Closure(): bool $transactionActive
     */
    public function __construct(
        private readonly \Closure $status,
        private readonly \Closure $transactionActive,
    ) {}

    /**
     * Capture matching invalidations issued by this backend during the operation.
     * Publish the receipt only after the source transaction commits.
     *
     * @template T
     * @param callable(): T $operation
     * @param list<string> $expect Refresh families
     * @return CapturedRefresh<T>
     */
    public function capture(callable $operation, array $expect): CapturedRefresh
    {
        if ([] === $expect || in_array('', $expect, true)) {
            throw new \InvalidArgumentException('Refresh families must be non-empty.');
        }

        $receipt = RefreshReceipt::issue();
        $id = $receipt->toString();
        $this->captures[$id] = array_values(array_unique($expect));
        try {
            $result = $operation();

            return new CapturedRefresh($result, isset($this->recorded[$id]) ? $receipt : null);
        } finally {
            unset($this->captures[$id], $this->recorded[$id]);
        }
    }

    /**
     * Check committed work. A zero timeout performs one observation.
     *
     * @param list<string>|null $only A subset of the expected families
     */
    public function await(RefreshReceipt $receipt, int $timeoutMilliseconds, ?array $only = null): RefreshWaitResult
    {
        if ($timeoutMilliseconds < 0) {
            throw new \InvalidArgumentException('Refresh timeout must be non-negative.');
        }
        if (($this->transactionActive)()) {
            throw new \LogicException('Refresh receipts must be checked outside a source transaction.');
        }

        $started = hrtime(true);
        do {
            $status = ($this->status)($receipt->toString());
            if (null === $status) {
                return RefreshWaitResult::Unknown;
            }
            $selected = $only ?? $status['expected'];
            if ([] === $selected || [] !== array_diff($selected, $status['expected'])) {
                throw new \InvalidArgumentException('The receipt does not cover the requested refresh families.');
            }
            if ([] === array_intersect($selected, $status['pending'])) {
                return RefreshWaitResult::Reached;
            }
            $remaining = $timeoutMilliseconds - ((hrtime(true) - $started) / 1_000_000);
            if ($remaining <= 0) {
                return RefreshWaitResult::TimedOut;
            }

            usleep(max(0, (int) min(10_000, ceil($remaining * 1_000))));
        } while (true);
    }

    /**
     * @internal
     * @return array<string, non-empty-list<string>>
     */
    public function activeCaptures(): array
    {
        return $this->captures;
    }

    /** @internal */
    public function record(string $id): void
    {
        $this->recorded[$id] = true;
    }
}
