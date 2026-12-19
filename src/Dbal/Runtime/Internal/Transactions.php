<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Closure;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/**
 * @internal Keep even a previously obtained manager ordered with the active pipeline.
 * @template P of Pipeline
 */
final class Transactions implements TransactionManager
{
    use ManagesTransactions;

    /** @var P|null */
    public private(set) ?Pipeline $pipeline = null;

    public function __construct(
        private readonly TransactionManager $inner,
    ) {}

    public function isTransactionActive(): bool
    {
        return $this->inner->isTransactionActive();
    }

    public function beginTransaction(): void
    {
        $this->control($this->inner->beginTransaction(...));
    }

    public function commit(): void
    {
        $this->control($this->inner->commit(...));
    }

    public function rollBack(): void
    {
        $this->control($this->inner->rollBack(...), rollback: $this->isTransactionActive());
    }

    public function setRollbackOnly(): void
    {
        $this->inner->setRollbackOnly();
    }

    /**
     * @template T
     * @param P $pipeline
     * @param callable(): T $work
     * @return T
     */
    public function run(Pipeline $pipeline, callable $work): mixed
    {
        $this->pipeline = $pipeline;
        try {
            return $pipeline->run($work);
        } finally {
            $this->pipeline = null;
        }
    }

    /** @param Closure(): void $operation */
    public function control(Closure $operation, bool $rollback = false): void
    {
        if (null === $this->pipeline) {
            $operation();
            return;
        }
        $this->pipeline->control($operation, $rollback);
    }
}
