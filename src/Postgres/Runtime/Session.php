<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use Throwable;
use Ultra\Transaction\TransactionManager;

/** PostgreSQL operations shared by storage components. Commands are submitted immediately and may still be pending on return. */
interface Session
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
     * @return Future<Rows>
     */
    public function query(string $sql, array $params = []): Future;

    /**
     * @param list<mixed> $params
     * @return Future<int>
     */
    public function execute(string $sql, array $params = []): Future;

    /** Finish pending work and report unobserved errors before handing the session back. */
    public function synchronize(): void;

    /** A later server error can be chained when validating earlier commands in a transaction. */
    public ?Throwable $pipelineError { get; }
}
