<?php

declare(strict_types=1);

namespace Ultra\Dbal_Doctrine;

use LogicException;
use Throwable;
use Ultra\Dbal\Future;
use Ultra\Dbal\Pipeline as Contract;

/** @internal Doctrine completes one command at a time. Remember even caught failures until scope exit. */
final class Pipeline implements Contract
{
    public private(set) ?Throwable $error = null;
    private bool $checking = false;

    public function __construct(
        private ?Connection $executor,
    ) {}

    public function query(string $sql, array $params = []): Future
    {
        $executor = $this->executor();
        try {
            return new Completed($this, $executor->query($sql, $params));
        } catch (Throwable $failure) {
            $this->error = $failure;

            throw $failure;
        }
    }

    public function execute(string $sql, array $params = []): Future
    {
        $executor = $this->executor();
        try {
            return new Completed($this, $executor->execute($sql, $params));
        } catch (Throwable $failure) {
            $this->error = $failure;

            throw $failure;
        }
    }

    public function synchronize(): void
    {
        $this->executor();
    }

    private function executor(): Connection
    {
        if ($this->checking || null === $this->executor) {
            throw new LogicException('The pipeline is closed or running a callback.');
        }
        if (null !== $this->error) {
            throw $this->error;
        }

        return $this->executor;
    }

    /**
     * @template T
     * @template U
     * @param callable(T): U $callback
     * @param T $value
     * @return U
     */
    public function apply(callable $callback, mixed $value): mixed
    {
        if (null === $this->executor) {
            return $callback($value);
        }
        $this->executor();
        $this->checking = true;
        try {
            return $callback($value);
        } catch (Throwable $failure) {
            $this->error = $failure;

            throw $failure;
        } finally {
            $this->checking = false;
        }
    }

    public function close(): void
    {
        $this->executor = null;
    }
}
