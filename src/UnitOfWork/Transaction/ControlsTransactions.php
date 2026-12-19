<?php

declare(strict_types=1);

namespace Ultra\Transaction;

use Closure;

/**
 * @internal Let the session owner finish pending work around transaction and savepoint commands.
 * @phpstan-require-implements TransactionManager
 */
trait ControlsTransactions
{
    /** @var (Closure(Closure(): void, bool): void)|null Installed only while the connection owns a pipeline. */
    private ?Closure $boundary = null;

    /**
     * @template T
     * @param Closure(Closure(): void, bool): void $boundary
     * @param callable(): T $work
     * @return T
     */
    public function withTransactionControl(Closure $boundary, callable $work): mixed
    {
        if (null !== $this->boundary) {
            throw new \LogicException('The transaction manager is already in use.');
        }
        $this->boundary = $boundary;
        try {
            return $work();
        } finally {
            $this->boundary = null;
        }
    }

    /** @param Closure(): void $operation */
    public function control(Closure $operation, bool $rollback = false): void
    {
        if (null === $this->boundary) {
            $operation();
            return;
        }
        ($this->boundary)($operation, $rollback && $this->isTransactionActive());
    }
}
