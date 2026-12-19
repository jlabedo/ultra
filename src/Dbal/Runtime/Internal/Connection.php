<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Throwable;
use Ultra\Dbal\Connection as Contract;
use Ultra\Dbal\Future;
use Ultra\Transaction\TransactionManager;

/** @internal */
abstract class Connection implements Contract
{
    private readonly Transactions $session;
    private int $depth = 0;

    protected function __construct(
        TransactionManager $owner,
        private readonly Pipeline $pipeline,
    ) {
        $this->session = new Transactions($owner, $pipeline);
    }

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
        return $this->session;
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
        if (!$this->session->isTransactionActive()) {
            return $this->session->transactional($work);
        }

        $managed = $this->pipeline->managed;
        $name = 'ultra_dbal_atomic_' . ++$this->depth;
        try {
            $this->session->control(fn() => $this->createSavepoint($name));
            $this->pipeline->managed = true;
            try {
                $value = $work();
                $this->session->control(fn() => $this->releaseSavepoint($name));
            } catch (Throwable $failure) {
                $this->session->control(fn() => $this->rollbackSavepoint($name), rollback: true);
                $this->session->control(fn() => $this->releaseSavepoint($name));
                throw $failure;
            }
            return $value;
        } finally {
            $this->pipeline->managed = $managed;
            --$this->depth;
        }
    }
}
