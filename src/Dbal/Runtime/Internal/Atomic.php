<?php

declare(strict_types=1);

namespace Ultra\Dbal\Internal;

use Ultra\Dbal\Connection;

/** @internal Keep savepoint errors on the same SQL path as other commands, without changing the owner's nesting level. */
final class Atomic
{
    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function run(Connection $connection, callable $work): mixed
    {
        $transactions = $connection->transactions();
        if (!$transactions->isTransactionActive()) {
            return $transactions->transactional($work);
        }

        // PostgreSQL resolves the most recent matching name. Release it on both paths
        // so an enclosing scope with the same name becomes visible again.
        $connection->execute('SAVEPOINT ultra_dbal_atomic');
        try {
            $value = $work();
        } catch (\Throwable $failure) {
            $connection->execute('ROLLBACK TO SAVEPOINT ultra_dbal_atomic');
            $connection->execute('RELEASE SAVEPOINT ultra_dbal_atomic');
            throw $failure;
        }
        $connection->execute('RELEASE SAVEPOINT ultra_dbal_atomic');
        return $value;
    }
}
