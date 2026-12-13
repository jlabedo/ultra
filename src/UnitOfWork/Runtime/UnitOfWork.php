<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\Transaction\NoTransactionManager;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

/** Coordinates one outer scope at a time. Participants are reused across sequential scopes. */
class UnitOfWork
{
    private bool $active = false;
    private bool $flushing = false;
    private bool $rollbackOnly = false;
    private bool $ownsTransaction = false;
    private bool $callerTransaction = false;

    /** @var iterable<UnitOfWorkParticipant> */
    private iterable $participants;

    /** @param iterable<UnitOfWorkParticipant>|UnitOfWorkParticipant $participants */
    public function __construct(
        iterable|UnitOfWorkParticipant $participants,
        private readonly TransactionManager $transactions = new NoTransactionManager(),
    ) {
        $this->participants = $participants instanceof UnitOfWorkParticipant ? [$participants] : $participants;
    }

    /** @return iterable<UnitOfWorkParticipant> */
    private function participants(): iterable
    {
        // Defer Symfony's tagged iterator until the unit itself can be injected into participants.
        if (!is_array($this->participants)) {
            $this->participants = iterator_to_array($this->participants, false);
        }

        return $this->participants;
    }

    public function ensureTransaction(): void
    {
        if (!$this->active) {
            throw new \LogicException('Start a unit of work with run() before requesting a transaction.');
        }
        if (!$this->callerTransaction && !$this->ownsTransaction && !$this->transactions->isTransactionActive()) {
            $this->transactions->beginTransaction();
            $this->ownsTransaction = true;
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    #[Around(static function (HandlerMatchContext $ctx): ?MatchResult {
        return MatchResult::apply();
    }, priority: -1000)]
    public function run(callable $work): mixed
    {
        if (!$this->active) {
            return $this->execute($work);
        }

        try {
            return $work();
        } catch (\Throwable $failure) {
            $this->rollbackOnly = true;
            throw $failure;
        }
    }

    /**
     * The caller owns the transaction or savepoint and handles failures.
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function runInTransaction(callable $work): mixed
    {
        if ($this->flushing) {
            // Synchronous projections contribute to the remaining flush participants.
            return $work();
        }
        if ($this->active) {
            throw new \LogicException('Cannot start a separate unit of work while another scope is active.');
        }

        return $this->execute($work, true);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function execute(callable $work, bool $callerTransaction = false): mixed
    {
        $this->active = true;
        $this->callerTransaction = $callerTransaction;
        try {
            $result = $work();
            if (!$this->rollbackOnly && $this->hasPendingChanges()) {
                $this->flush();
            }
            if ($this->rollbackOnly) {
                if ($callerTransaction) {
                    throw new \LogicException('The unit of work is rollback-only.');
                }
                $this->abort();
            } elseif ($this->ownsTransaction) {
                $this->transactions->commit();
            }

            return $result;
        } catch (\Throwable $failure) {
            $this->abort();
            throw $failure;
        } finally {
            $this->active = false;
            $this->rollbackOnly = false;
            $this->ownsTransaction = false;
            $this->callerTransaction = false;
            $this->clear();
        }
    }

    private function abort(): void
    {
        if ($this->callerTransaction || !$this->transactions->isTransactionActive()) {
            return;
        }

        if ($this->ownsTransaction) {
            $this->transactions->rollBack();
        } else {
            $this->transactions->setRollbackOnly();
        }
    }

    public function hasPendingChanges(): bool
    {
        foreach ($this->participants() as $participant) {
            if ($participant->hasPendingChanges()) {
                return true;
            }
        }

        return false;
    }

    public function flush(): void
    {
        if ($this->flushing || $this->rollbackOnly) {
            throw new \LogicException('Cannot flush a unit of work already flushing or marked rollback-only.');
        }
        if (!$this->active) {
            $this->transactions->transactional($this->flushParticipants(...), TransactionMode::JoinOrStart);
            return;
        }

        try {
            $this->ensureTransaction();
            $this->flushParticipants();
        } catch (\Throwable $failure) {
            $this->rollbackOnly = true;
            throw $failure;
        }
    }

    private function flushParticipants(): void
    {
        $this->flushing = true;
        try {
            foreach ($this->participants() as $participant) {
                $participant->flush();
            }
        } finally {
            $this->flushing = false;
        }
    }

    public function clear(): void
    {
        foreach ($this->participants() as $participant) {
            $participant->clear();
        }
    }

    public function isTransactionActive(): bool
    {
        return $this->transactions->isTransactionActive();
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function markRollbackOnly(): void
    {
        if ($this->active) {
            $this->rollbackOnly = true;
        }
    }

    public function isRollbackOnly(): bool
    {
        return $this->rollbackOnly;
    }
}
