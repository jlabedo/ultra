<?php

declare(strict_types=1);

namespace Ultra\CacheRefresh;

final readonly class RefreshTracking
{
    /**
     * @internal Constructed by the CacheRefresh backend.
     * @param \Closure(string): (?array{expected: list<string>, pending: list<string>}) $status
     * @param \Closure(): bool $transactionActive
     * @param (\Closure(string, non-empty-list<string>, float): bool)|null $progress
     */
    public function __construct(
        private \Closure $status,
        private \Closure $transactionActive,
        private RefreshCaptures $captures = new RefreshCaptures(),
        private ?\Closure $progress = null,
    ) {}

    /** @internal
     * @param \Closure(string, non-empty-list<string>, float): bool $progress
     */
    public function withProgress(\Closure $progress): self
    {
        return new self($this->status, $this->transactionActive, $this->captures, $progress);
    }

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
        $this->captures->active[$id] = array_values(array_unique($expect));
        try {
            $result = $operation();

            return new CapturedRefresh($result, isset($this->captures->recorded[$id]) ? $receipt : null);
        } finally {
            unset($this->captures->active[$id], $this->captures->recorded[$id]);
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

        $deadline = (hrtime(true) / 1_000_000) + $timeoutMilliseconds;
        do {
            $status = ($this->status)($receipt->toString());
            if (null === $status) {
                return RefreshWaitResult::Unknown;
            }
            $selected = $only ?? $status['expected'];
            if ([] === $selected || [] !== array_diff($selected, $status['expected'])) {
                throw new \InvalidArgumentException('The receipt does not cover the requested refresh families.');
            }
            $pending = array_values(array_intersect($selected, $status['pending']));
            if ([] === $pending) {
                return RefreshWaitResult::Reached;
            }
            if ((hrtime(true) / 1_000_000) >= $deadline) {
                return RefreshWaitResult::TimedOut;
            }
            if (null !== $this->progress && ($this->progress)($receipt->toString(), $pending, $deadline)) {
                continue;
            }

            $remaining = $deadline - (hrtime(true) / 1_000_000);
            usleep(max(0, (int) min(10_000, ceil($remaining * 1_000))));
        } while (true);
    }

    /**
     * @internal
     * @return array<string, non-empty-list<string>>
     */
    public function activeCaptures(): array
    {
        return $this->captures->active;
    }

    /** @internal */
    public function record(string $id): void
    {
        $this->captures->recorded[$id] = true;
    }
}
