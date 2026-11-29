<?php

declare(strict_types=1);

namespace Ultra\Testing\InMemory;

/** Holds the rollback participants of a single test session. */
final class InMemoryTransactions
{
    /** @var list<\Closure(): (\Closure(): void)> */
    private array $participants = [];

    /** @var list<\Closure(): void>|null */
    private ?array $restorers = null;

    private bool $rollbackOnly = false;

    /**
     * Register a callback that captures a participant's state and returns its rollback action.
     *
     * @param \Closure(): (\Closure(): void) $snapshot
     */
    public function enlist(\Closure $snapshot): void
    {
        if (null !== $this->restorers) {
            $this->restorers[] = $snapshot();
        }
        $this->participants[] = $snapshot;
    }

    /** @internal */
    public function isActive(): bool
    {
        return null !== $this->restorers;
    }

    /**
     * @internal
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function withSnapshots(callable $operation): mixed
    {
        $this->restorers = [];
        try {
            foreach ($this->participants as $snapshot) {
                $this->restorers[] = $snapshot();
            }

            return $operation();
        } catch (\Throwable $exception) {
            $rollbackFailure = null;
            foreach (array_reverse($this->restorers) as $restore) {
                try {
                    $restore();
                } catch (\Throwable $failure) {
                    $rollbackFailure ??= $failure;
                }
            }
            if (null !== $rollbackFailure) {
                throw new \RuntimeException(
                    'An in-memory rollback could not restore every participant: ' . $rollbackFailure->getMessage(),
                    previous: $exception,
                );
            }

            throw $exception;
        } finally {
            $this->restorers = null;
            $this->rollbackOnly = false;
        }
    }

    /**
     * @internal
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function join(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (\Throwable $exception) {
            $this->rollbackOnly = true;

            throw $exception;
        }
    }

    /** @internal */
    public function assertCommittable(): void
    {
        if ($this->rollbackOnly) {
            throw new \RuntimeException('The in-memory transaction was marked rollback-only.');
        }
    }
}
