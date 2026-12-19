<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use LogicException;
use Throwable;
use Ultra\Dbal\Future;
use Ultra\Dbal\Pipeline as Contract;

/** @internal Execute immediately, but share autocommit failures until the next synchronization. */
final class Pipeline implements Contract
{
    public ?Throwable $error {
        get => $this->rejected?->failure;
    }

    private ?Rejected $rejected = null;
    private bool $checking = false;
    private int $group = 0;

    public function __construct(
        private ?Connection $executor,
        private readonly bool $deferErrors,
    ) {}

    public function query(string $sql, array $params = []): Future
    {
        return $this->submit(static fn(Connection $db) => $db->query($sql, $params));
    }

    public function execute(string $sql, array $params = []): Future
    {
        return $this->submit(static fn(Connection $db) => $db->execute($sql, $params));
    }

    /**
     * @template T
     * @param callable(Connection): T $work
     * @return Future<T>
     */
    private function submit(callable $work): Future
    {
        $executor = $this->executor();
        if (null !== $this->rejected) {
            if ($this->rejected->reported) {
                throw $this->rejected->failure;
            }
            return $this->rejected;
        }
        try {
            return new Completed($this, $this->group, $work($executor));
        } catch (Throwable $failure) {
            $this->rejected = new Rejected($failure);
            if (!$this->deferErrors) {
                $this->rejected->await();
            }

            return $this->rejected;
        }
    }

    public function synchronize(): void
    {
        $this->executor();
        $this->rejected?->await();
        ++$this->group;
    }

    public function await(int $group): void
    {
        if (!$this->deferErrors || $group !== $this->group) {
            return;
        }
        if (null === $this->executor) {
            $this->rejected?->await();
            return;
        }
        $this->synchronize();
    }

    private function executor(): Connection
    {
        if ($this->checking || null === $this->executor) {
            throw new LogicException('The pipeline is closed or running a callback.');
        }

        return $this->executor;
    }

    /**
     * @template T
     * @template U
     * @param callable(T): U $callback
     * @param T $value
     * @return Future<U>
     */
    public function apply(int $group, callable $callback, mixed $value): Future
    {
        if (null === $this->executor || $this->deferErrors && $group !== $this->group) {
            $this->await($group);
            return new Completed($this, $group, $callback($value));
        }

        return $this->submit(function () use ($callback, $value) {
            $this->checking = true;
            try {
                return $callback($value);
            } finally {
                $this->checking = false;
            }
        });
    }

    public function close(): void
    {
        $this->executor = null;
    }
}
