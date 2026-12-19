<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Ultra\Transaction\ControlsTransactions;
use Ultra\Transaction\ManagesTransactions;
use Ultra\Transaction\TransactionManager;

/** @internal Coordinate transaction commands for a native session or a custom transaction manager. */
final class PipelineTransactions implements TransactionManager
{
    use ControlsTransactions;
    use ManagesTransactions;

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
        $this->control($this->inner->rollBack(...), rollback: true);
    }

    public function setRollbackOnly(): void
    {
        $this->inner->setRollbackOnly();
    }
}
