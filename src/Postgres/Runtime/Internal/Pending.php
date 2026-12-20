<?php

declare(strict_types=1);

namespace Ultra\Postgres\Internal;

use Ultra\Postgres\Future;

/**
 * @internal Each branch retains the group's outcome, even when its parent is discarded.
 * @template T
 * @implements Future<T>
 */
final class Pending implements Future
{
    /** @var T */
    private mixed $value;
    /** @var list<array{callable(T): mixed, self<mixed>}> */
    private array $callbacks = [];

    public function __construct(
        public readonly Batch $group,
    ) {}

    /** @return T */
    public function await(): mixed
    {
        $this->group->pipeline?->synchronize($this->group);
        if (null !== $this->group->failure) {
            $this->group->observed = true;
            throw $this->group->failure;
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
        /** @var self<U> $child */
        $child = new self($this->group);
        if (null === $this->group->pipeline) {
            $child->resolve($callback($this->await()));
        } else {
            $this->group->pipeline->assertAvailable();
            $this->callbacks[] = [$callback, $child];
        }

        return $child;
    }

    /** @param T $value */
    public function resolve(mixed $value): void
    {
        $this->value = $value;
        $callbacks = $this->callbacks;
        $this->callbacks = [];
        foreach ($callbacks as [$callback, $child]) {
            $child->resolve($callback($value));
        }
    }
}
