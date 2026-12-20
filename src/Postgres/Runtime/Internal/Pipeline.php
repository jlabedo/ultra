<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use LogicException;
use Throwable;
use Ultra\Postgres\Future;
use Ultra\Postgres\Rows;

/**
 * @internal Autocommit commands settle independently. Transactional commands share one outcome.
 * @template C
 * @template R of Rows
 */
abstract class Pipeline
{
    /** @var list<array{C, Pending<R|int>}> */
    protected array $commands = [];
    /** @var list<Batch> Failures passed while awaiting a later result. */
    private array $failures = [];
    protected private(set) ?Batch $transaction = null;
    /** Only the transaction owner can clear a failure after rollback. */
    public bool $managed = false;
    private bool $busy = false;
    public protected(set) ?Throwable $error = null;

    final public function __destruct()
    {
        $this->release();
        if ([] !== $this->commands || null !== $this->unobservedFailure()) {
            trigger_error(
                'Unconsumed database work. Await the future or call synchronize() before releasing the connection.',
                E_USER_WARNING,
            );
        }
    }

    final public function assertAvailable(): void
    {
        if ($this->busy) {
            throw new LogicException('The pipeline is synchronizing.');
        }
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    /**
     * @param list<mixed> $params
     * @return ($countOnly is true ? Future<int> : Future<R>)
     */
    abstract public function submit(string $sql, array $params, bool $countOnly): Future;

    final protected function beforeSubmit(int $limit): void
    {
        $this->assertAvailable();
        if ((count($this->commands) + count($this->failures)) >= $limit) {
            $this->synchronize();
        }
    }

    /**
     * @param C $command
     * @return Pending<R|int>
     */
    final protected function enqueue(mixed $command, bool $transactional): Pending
    {
        $batch = $transactional ? ($this->transaction ??= new Batch($this)) : new Batch($this);
        /** @var Pending<R|int> $future */
        $future = new Pending($batch);
        $this->commands[] = [$command, $future];

        return $future;
    }

    /**
     * @param C $command
     * @return R|int
     */
    abstract protected function receiveOne(mixed $command): mixed;

    /** Resolve the successful prefix in order, even when a later command failed. */
    abstract protected function receiveTransaction(): void;

    protected function release(): void {}

    final public function synchronize(?Batch $target = null): void
    {
        $this->assertAvailable();
        $this->busy = true;
        try {
            if (null !== $this->transaction) {
                $this->settleTransaction($this->transaction);
            } else {
                $this->settleIndependent($target);
            }
        } finally {
            $this->busy = false;
            if ([] === $this->commands) {
                $this->release();
            }
        }
        if (null === $target) {
            $failure = $this->unobservedFailure();
            $this->failures = [];
            if (null !== $failure) {
                throw $failure;
            }
        }
    }

    private function unobservedFailure(): ?Throwable
    {
        foreach ($this->failures as $batch) {
            if (!$batch->observed) {
                return $batch->failure;
            }
        }
        return null;
    }

    final public function recovered(): void
    {
        $this->error = null;
    }

    private function settleTransaction(Batch $transaction): void
    {
        try {
            $this->receiveTransaction();
            if (null !== $this->error) {
                throw $this->error;
            }
        } catch (Throwable $failure) {
            $transaction->failure = $failure;
            $this->error = $this->managed ? $failure : null;
            throw $failure;
        } finally {
            $transaction->pipeline = null;
            $this->transaction = null;
            $this->commands = [];
        }
    }

    private function settleIndependent(?Batch $target): void
    {
        while ([] !== $this->commands) {
            [$command, $future] = array_shift($this->commands);
            try {
                $future->resolve($this->receiveOne($command));
            } catch (Throwable $failure) {
                $future->group->failure = $failure;
                if ($future->group !== $target) {
                    $this->failures[] = $future->group;
                }
            } finally {
                $future->group->pipeline = null;
            }
            if ($future->group === $target) {
                break;
            }
        }
    }
}
