<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use Closure;
use Doctrine\DBAL\Connection as Doctrine;
use Throwable;
use Ultra\Dbal\Future;
use Ultra\Dbal\Internal\Completed as Immediate;
use Ultra\Dbal\Internal\Pipeline as BasePipeline;

/** @internal Doctrine executes immediately. Remember the first failure even when its future is discarded. */
final class Pipeline extends BasePipeline
{
    private ?Throwable $firstFailure = null;
    private int $generation = 0;

    public function __construct(
        private Doctrine $connection,
    ) {}

    protected function close(): void
    {
        unset($this->connection);
    }

    protected function executeControl(Closure $operation): void
    {
        // Futures completed before this boundary retain their own outcome.
        ++$this->generation;
        $this->firstFailure = null;
        $operation();
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return Future<T>
     */
    public function submit(callable $work, ?bool $afterFailure = null): Future
    {
        $this->assertAvailable();
        try {
            return new Completed($this, $this->generation, $work(), $afterFailure ?? null !== $this->firstFailure);
        } catch (Throwable $failure) {
            $this->firstFailure ??= $failure;
            if ($this->connection->isTransactionActive()) {
                $this->observeFailure();
                throw $failure;
            }
            return new Rejected($this, $failure);
        }
    }

    public function synchronize(): void
    {
        $this->assertOpen();
        $this->observeFailure();
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    /** Stop submissions once a read reaches or passes the first failed command. */
    public function observeFailure(): void
    {
        $this->error = $this->firstFailure;
    }

    /**
     * @template T
     * @template U
     * @param callable(T): U $callback
     * @param T $value
     * @return Future<U>
     */
    public function apply(callable $callback, mixed $value, bool $afterFailure, int $generation): Future
    {
        if ($this->closed || $generation !== $this->generation) {
            return new Immediate($callback($value));
        }
        return $this->submit(function () use ($callback, $value) {
            $this->busy = true;
            try {
                return $callback($value);
            } finally {
                $this->busy = false;
            }
        }, $afterFailure);
    }
}
