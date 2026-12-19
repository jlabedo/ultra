<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use Ultra\Transaction\TransactionManager;

/** One PostgreSQL session. Immediate operations and pipeline groups share any active transaction. */
interface Connection
{
    public function transactions(): TransactionManager;

    /**
     * Own a transaction or isolate nested work behind a savepoint. Let failures escape the callback.
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function atomic(callable $work): mixed;

    /** @param list<mixed> $params */
    public function query(string $sql, array $params = []): Result;

    /** @param list<mixed> $params */
    public function execute(string $sql, array $params = []): int;

    /**
     * Without an explicit transaction, writes can commit before validation or scope exit.
     * @template T
     * @param callable(Pipeline): T $work
     * @return T
     */
    public function pipeline(callable $work): mixed;
}
