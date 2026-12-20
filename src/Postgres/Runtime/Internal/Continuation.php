<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Ultra\Postgres\Future;

/**
 * @internal A dependent read executes once, outside driver validation.
 * @template T
 * @implements Future<T>
 */
final class Continuation implements Future
{
    /** @var T */
    private mixed $value;
    private ?\Throwable $failure = null;
    private bool $running = false;

    /** @param \Closure(): T $work */
    public function __construct(
        private ?\Closure $work,
    ) {}

    /** @return T */
    public function await(): mixed
    {
        if ($this->running) {
            throw new \LogicException('A continuation cannot await itself.');
        }
        if (null !== $this->work) {
            $this->running = true;
            try {
                $this->value = ($this->work)();
            } catch (\Throwable $failure) {
                $this->failure = $failure;
            } finally {
                $this->running = false;
                $this->work = null;
            }
        }
        if (null !== $this->failure) {
            throw $this->failure;
        }
        return $this->value;
    }

    /**
     * @template U
     * @param callable(T): U $callback
     * @return Future<U>
     */
    public function then(callable $callback): Future
    {
        if (null === $this->work) {
            return new Completed($callback($this->await()));
        }
        return new self(fn() => $callback($this->await()));
    }
}
