<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Throwable;
use Ultra\Dbal\Connection as Contract;
use Ultra\Transaction\TransactionManager;

/**
 * @internal
 * @template P of Pipeline
 */
abstract class Connection implements Contract
{
    /** @var Transactions<P> */
    protected readonly Transactions $session;
    private int $depth = 0;

    protected function __construct(TransactionManager $owner)
    {
        $this->session = new Transactions($owner);
    }

    final public function transactions(): TransactionManager
    {
        return $this->session;
    }

    public ?Throwable $pipelineError {
        get => $this->session->pipeline?->error;
    }

    final public function synchronize(): void
    {
        $this->session->pipeline?->synchronize();
    }

    final public function pipeline(callable $work): mixed
    {
        if (null === $this->session->pipeline) {
            return $this->openPipeline($work);
        }
        $this->session->pipeline->assertAvailable();
        return $work();
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    abstract protected function openPipeline(callable $work): mixed;

    abstract protected function createSavepoint(string $name): void;

    abstract protected function rollbackSavepoint(string $name): void;

    abstract protected function releaseSavepoint(string $name): void;

    final public function atomic(callable $work): mixed
    {
        if (!$this->session->isTransactionActive()) {
            return $this->session->transactional($work);
        }

        $name = 'ultra_dbal_atomic_' . ++$this->depth;
        try {
            $this->session->control(fn() => $this->createSavepoint($name));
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
            --$this->depth;
        }
    }
}
