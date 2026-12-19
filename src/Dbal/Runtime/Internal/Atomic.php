<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Closure;
use Throwable;
use Ultra\Transaction\DbalTransactionManager;

/** @internal Keep savepoint commands synchronous without changing the owner's transaction nesting level. */
final class Atomic
{
    /**
     * @template T
     * @param callable(): T $work
     * @param Closure(string): int $execute Execute savepoints synchronously on the same session.
     * @return T
     */
    public static function run(
        DbalTransactionManager|PipelineTransactions $transactions,
        callable $work,
        Closure $execute,
    ): mixed {
        if (!$transactions->isTransactionActive()) {
            return $transactions->transactional($work);
        }

        // PostgreSQL resolves the most recent matching name. Release it on both paths
        // so an enclosing scope with the same name becomes visible again.
        $transactions->control(static fn() => $execute('SAVEPOINT ultra_dbal_atomic'));
        try {
            $value = $work();
            $transactions->control(static fn() => $execute('RELEASE SAVEPOINT ultra_dbal_atomic'));
        } catch (Throwable $failure) {
            $transactions->control(static fn() => $execute('ROLLBACK TO SAVEPOINT ultra_dbal_atomic'), rollback: true);
            $transactions->control(static fn() => $execute('RELEASE SAVEPOINT ultra_dbal_atomic'));
            throw $failure;
        }
        return $value;
    }
}
