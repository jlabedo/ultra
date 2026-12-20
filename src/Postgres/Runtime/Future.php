<?php

declare(strict_types=1);

namespace Ultra\Postgres;

/** @template-covariant T */
interface Future
{
    /** @return T */
    public function await(): mixed;

    /**
     * @template U
     * @param callable(T): U $callback
     * @return Future<U>
     */
    public function then(callable $callback): Future;
}
