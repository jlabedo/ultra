<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use LogicException;
use Throwable;
use Ultra\Dbal\Future;

/** @internal Doctrine executes immediately. Remember the first failure even when its future is discarded. */
final class Pipeline
{
    private ?Throwable $firstFailure = null;
    private bool $checking = false;
    private bool $closed = false;
    public private(set) ?Throwable $error = null;

    public function __construct(
        private readonly bool $deferErrors,
    ) {}

    /**
     * @template T
     * @param callable(): T $work
     * @return Future<T>
     */
    public function submit(callable $work, ?bool $afterFailure = null): Future
    {
        $this->assertAvailable();
        try {
            return new Completed($this, $work(), $afterFailure ?? null !== $this->firstFailure);
        } catch (Throwable $failure) {
            $this->firstFailure ??= $failure;
            if (!$this->deferErrors) {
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

    public function assertAvailable(): void
    {
        $this->assertOpen();
        if (null !== $this->error) {
            throw $this->error;
        }
    }

    public function assertOpen(): void
    {
        if ($this->checking || $this->closed) {
            throw new LogicException('The pipeline is closed or running a callback.');
        }
    }

    /**
     * @template T
     * @template U
     * @param callable(T): U $callback
     * @param T $value
     * @return Future<U>
     */
    public function apply(callable $callback, mixed $value, bool $afterFailure): Future
    {
        if ($this->closed) {
            return new Completed($this, $callback($value));
        }
        return $this->submit(function () use ($callback, $value) {
            $this->checking = true;
            try {
                return $callback($value);
            } finally {
                $this->checking = false;
            }
        }, $afterFailure);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
