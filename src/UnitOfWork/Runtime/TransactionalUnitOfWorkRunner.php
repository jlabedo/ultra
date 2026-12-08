<?php

declare(strict_types=1);

namespace Ultra\UnitOfWork;

use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\Transaction\TransactionManager;
use Ultra\Transaction\TransactionMode;

final class TransactionalUnitOfWorkRunner implements UnitOfWorkRunner
{
    private bool $active = false;

    private bool $rollbackOnly = false;

    public function __construct(
        private UnitOfWork $unitOfWork,
        private TransactionManager $transactionManager,
    ) {}

    #[Around(static function (HandlerMatchContext $ctx): ?MatchResult {
        return MatchResult::apply();
    }, priority: -1000)]
    public function run(callable $work): mixed
    {
        if ($this->active) {
            try {
                return $work();
            } catch (\Throwable $e) {
                $this->markRollbackOnly();

                throw $e;
            }
        }

        return $this->execute($work, function (): void {
            $this->transactionManager->transactional($this->unitOfWork->flush(...), TransactionMode::JoinOrStart);
        });
    }

    /**
     * Run a separate work scope in a transaction managed and finalized by the caller.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function runInTransaction(callable $work): mixed
    {
        if ($this->active) {
            throw new \LogicException('Cannot start a separate unit of work while another scope is active.');
        }

        return $this->execute(
            function () use ($work): mixed {
                $result = $work();
                if ($this->rollbackOnly) {
                    throw new \LogicException('The unit of work is rollback-only.');
                }

                return $result;
            },
            $this->unitOfWork->flush(...),
        );
    }

    /**
     * @template T
     * @param callable(): T $work
     * @param callable(): void $flush
     * @return T
     */
    private function execute(callable $work, callable $flush): mixed
    {
        $this->active = true;
        $this->rollbackOnly = false;

        try {
            $result = $work();

            // @mago-expect analyser:redundant-logical-operation
            if (!$this->rollbackOnly && $this->unitOfWork->hasPendingChanges()) {
                $flush();
            }

            return $result;
        } finally {
            $this->active = false;
            $this->rollbackOnly = false;
            $this->unitOfWork->clear();
        }
    }

    public function hasActiveTransaction(): bool
    {
        return $this->active;
    }

    public function markRollbackOnly(): void
    {
        if (!$this->active) {
            return;
        }

        $this->rollbackOnly = true;
    }

    public function isRollbackOnly(): bool
    {
        return $this->rollbackOnly;
    }
}
