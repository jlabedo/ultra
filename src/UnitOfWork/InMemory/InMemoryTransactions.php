<?php

declare(strict_types=1);

namespace Ultra\InMemory;

/** Holds the rollback participants of one shared memory store. */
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

    public function beginTransaction(): void
    {
        $this->restorers = [];
        try {
            foreach ($this->participants as $snapshot) {
                $this->restorers[] = $snapshot();
            }
        } catch (\Throwable $failure) {
            $this->rollBack();
            throw $failure;
        }
    }

    public function clear(): void
    {
        $this->restorers = null;
        $this->rollbackOnly = false;
    }

    public function rollBack(): void
    {
        $failure = null;
        foreach (array_reverse($this->restorers ?? []) as $restore) {
            try {
                $restore();
            } catch (\Throwable $exception) {
                $failure ??= $exception;
            }
        }
        $this->clear();
        if (null !== $failure) {
            throw new \RuntimeException(
                'An in-memory rollback could not restore every participant.',
                previous: $failure,
            );
        }
    }

    public function setRollbackOnly(): void
    {
        $this->rollbackOnly = true;
    }

    /** @internal */
    public function assertCommittable(): void
    {
        if ($this->rollbackOnly) {
            throw new \RuntimeException('The in-memory transaction was marked rollback-only.');
        }
    }
}
