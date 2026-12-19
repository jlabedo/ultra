<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Closure;
use LogicException;
use Throwable;

/** @internal One outer scope owns synchronization and cleanup. */
abstract class Pipeline
{
    protected bool $busy = false;
    protected bool $closed = false;
    public protected(set) ?Throwable $error = null;

    abstract public function synchronize(): void;

    abstract protected function close(): void;

    /** @param Closure(): void $operation */
    abstract protected function executeControl(Closure $operation): void;

    /** @param Closure(): void $operation */
    final public function control(Closure $operation, bool $rollback): void
    {
        try {
            $this->synchronize();
        } catch (Throwable $failure) {
            // A rejected group must not prevent rollback or mask the caller's exception.
            if (!$rollback || $failure !== $this->error) {
                throw $failure;
            }
        }
        $this->busy = true;
        try {
            $this->executeControl($operation);
            if ($rollback) {
                $this->error = null;
            }
        } finally {
            $this->busy = false;
        }
    }

    final protected function assertOpen(): void
    {
        if ($this->closed || $this->busy) {
            throw new LogicException('The pipeline is closed or synchronizing.');
        }
    }

    final public function assertAvailable(): void
    {
        $this->assertOpen();
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    final public function run(callable $work): mixed
    {
        $failure = null;
        try {
            $value = $work();
        } catch (Throwable $error) {
            $failure = $error;
            $value = null;
        }
        // Always drain, preserving an earlier application failure.
        try {
            $this->synchronize();
        } catch (Throwable $error) {
            $failure ??= $error;
        } finally {
            $this->closed = true;
            $this->close();
        }
        if (null !== $failure) {
            throw $failure;
        }

        return $value;
    }
}
