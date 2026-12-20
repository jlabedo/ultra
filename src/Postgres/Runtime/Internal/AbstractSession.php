<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Throwable;
use Ultra\Postgres\Future;
use Ultra\Postgres\Rows;
use Ultra\Postgres\Session as Contract;
use Ultra\Transaction\TransactionManager;

/**
 * @internal
 * @template R of Rows
 */
abstract class AbstractSession implements Contract
{
    private readonly Transactions $transactions;
    private int $depth = 0;

    /** @param Pipeline<mixed, R> $pipeline */
    protected function __construct(
        TransactionManager $owner,
        private readonly Pipeline $pipeline,
    ) {
        $this->transactions = new Transactions($owner, $pipeline);
    }

    /**
     * @param list<mixed> $params
     * @return Future<R>
     */
    final public function query(string $sql, array $params = []): Future
    {
        return $this->pipeline->submit($sql, $params, false);
    }

    final public function execute(string $sql, array $params = []): Future
    {
        return $this->pipeline->submit($sql, $params, true);
    }

    final public function transactions(): TransactionManager
    {
        return $this->transactions;
    }

    public ?Throwable $pipelineError {
        get => $this->pipeline->error;
    }

    final public function synchronize(): void
    {
        $this->pipeline->synchronize();
    }

    abstract protected function createSavepoint(string $name): void;

    abstract protected function rollbackSavepoint(string $name): void;

    abstract protected function releaseSavepoint(string $name): void;

    final public function atomic(callable $work): mixed
    {
        if (!$this->transactions->isTransactionActive()) {
            return $this->transactions->transactional($work);
        }

        $managed = $this->pipeline->managed;
        $name = 'ultra_postgres_atomic_' . ++$this->depth;
        try {
            $this->transactions->control(fn() => $this->createSavepoint($name));
            $this->pipeline->managed = true;
            try {
                $value = $work();
                $this->transactions->control(fn() => $this->releaseSavepoint($name));
            } catch (Throwable $failure) {
                $this->transactions->control(fn() => $this->rollbackSavepoint($name), rollback: true);
                $this->transactions->control(fn() => $this->releaseSavepoint($name));
                throw $failure;
            }
            return $value;
        } finally {
            $this->pipeline->managed = $managed;
            --$this->depth;
        }
    }
}
