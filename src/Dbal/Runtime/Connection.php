<?php

declare(strict_types=1);

namespace Ultra\Dbal;

use Throwable;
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

    /**
     * @param list<mixed> $params
     * @return Future<Result>
     */
    public function query(string $sql, array $params = []): Future;

    /**
     * @param list<mixed> $params
     * @return Future<int>
     */
    public function execute(string $sql, array $params = []): Future;

    /**
     * Join an existing pipeline or finish outstanding work on exit from the outermost scope.
     * Use transactions() or atomic() for transaction boundaries within the pipeline.
     * Without an explicit transaction, writes can commit before validation or scope exit.
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function pipeline(callable $work): mixed;

    /** Finish pending work on this connection. */
    public function synchronize(): void;

    /** A later server error can be chained when validating earlier commands in a transaction. */
    public ?Throwable $pipelineError { get; }
}
