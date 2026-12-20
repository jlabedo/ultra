<?php

declare(strict_types=1);

namespace Ultra\Postgres;

use Ultra\Postgres\Internal\Completed;
use Ultra\Postgres\Internal\Continuation;

final class Futures
{
    /**
     * @template T
     * @param T $value
     * @return Future<T>
     */
    public static function value(mixed $value): Future
    {
        return new Completed($value);
    }

    /**
     * Continue after await has released the driver. Unlike a then() callback,
     * this step can submit dependent queries. Await the result to run it.
     * @template T
     * @template U
     * @param Future<T> $source
     * @param callable(T): U $work
     * @return Future<U>
     */
    public static function after(Future $source, callable $work): Future
    {
        if ($source instanceof Completed) {
            return $source->then($work);
        }
        return new Continuation(static fn() => $work($source->await()));
    }

    /**
     * Release a tracked read once its result or failure has been consumed.
     * @template T
     * @param Future<T> $source
     * @param callable(): void $release
     * @return Future<T>
     */
    public static function finally(Future $source, callable $release): Future
    {
        if ($source instanceof Completed) {
            $release();
            return $source;
        }
        return new Continuation(static function () use ($source, $release) {
            try {
                return $source->await();
            } finally {
                $release();
            }
        });
    }

    /**
     * @template K of array-key
     * @template T
     * @param array<K,Future<T>> $reads
     * @return Future<array<K,T>>
     */
    public static function all(array $reads): Future
    {
        foreach ($reads as $read) {
            if (!$read instanceof Completed) {
                return new Continuation(static fn(): array => array_map(
                    static fn(Future $item) => $item->await(),
                    $reads,
                ));
            }
        }
        return self::value(array_map(static fn(Future $item) => $item->await(), $reads));
    }
}
