<?php

declare(strict_types=1);

namespace Ultra\Time\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Time\Duration as NativeDuration;
use Time\TimeException;
use Ultra\Time\Duration;

/** @internal */
#[CoversClass(Duration::class)]
final class ElapsedTimeArithmeticTest extends TestCase
{
    public function test_native_conversion_preserves_signed_microseconds(): void
    {
        foreach ([0, 1_000_001, -1_000_001] as $microseconds) {
            $duration = Duration::microseconds($microseconds);
            $native = $duration->toNative();

            static::assertSame($microseconds < 0, $native->negative);
            static::assertSame((abs($microseconds) % 1_000_000) * 1_000, $native->nanoseconds);
            static::assertEquals($duration, Duration::fromNative($native));
        }
    }

    public function test_native_fractions_truncate_toward_zero(): void
    {
        $native = NativeDuration::fromSeconds(1, 1_999);

        static::assertSame(1_000_001, Duration::fromNative($native)->inMicroseconds());
        static::assertSame(-1_000_001, Duration::fromNative($native->negate())->inMicroseconds());
        static::assertEquals(Duration::zero(), Duration::fromNative(NativeDuration::fromNanoseconds(999)));
    }

    public function test_scaling_and_comparison_preserve_signed_integer_precision(): void
    {
        $duration = Duration::microseconds(-5);

        static::assertSame(-15, $duration->multiplyBy(3)->inMicroseconds());
        static::assertSame(-2, $duration->divideBy(2)->inMicroseconds());
        static::assertSame(-5, $duration->inMicroseconds());
        static::assertSame(-1, Duration::compare($duration, Duration::zero()));
        static::assertSame(0, Duration::compare($duration->multiplyBy(0), Duration::zero()));
        static::assertSame(1, Duration::compare(Duration::microseconds(PHP_INT_MAX), $duration));
        static::assertSame(intdiv(PHP_INT_MAX, 2), Duration::microseconds(PHP_INT_MAX)->divideBy(2)->inMicroseconds());
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('invalidOperations')]
    public function test_invalid_operations_are_rejected(\Closure $operation, string $exception): void
    {
        $this->expectException($exception);
        $operation();
    }

    /** @return iterable<string, array{\Closure, class-string<\Throwable>}> */
    public static function invalidOperations(): iterable
    {
        yield 'native overflow' => [
            static fn() => Duration::microseconds(PHP_INT_MAX)->toNative(),
            TimeException::class,
        ];
        yield 'native underflow' => [
            static fn() => Duration::microseconds(PHP_INT_MIN)->toNative(),
            TimeException::class,
        ];
        yield 'negative factor' => [static fn() => Duration::seconds(1)->multiplyBy(-1), \ValueError::class];
        yield 'negative divisor' => [static fn() => Duration::seconds(1)->divideBy(-1), \ValueError::class];
        yield 'zero divisor' => [static fn() => Duration::seconds(1)->divideBy(0), \DivisionByZeroError::class];
        yield 'multiplication overflow' => [
            static fn() => Duration::microseconds(PHP_INT_MAX)->multiplyBy(2),
            \OverflowException::class,
        ];
    }

    public function test_signed_arithmetic_preserves_the_operands(): void
    {
        $left = Duration::seconds(1.5);
        $right = Duration::milliseconds(250);

        static::assertSame(1_750_000, $left->add($right)->inMicroseconds());
        static::assertSame(1_250_000, $left->sub($right)->inMicroseconds());
        static::assertSame(1_250_000, $left->subtract($right)->inMicroseconds());
        static::assertSame(-1_500_000, $left->negate()->inMicroseconds());
        static::assertSame(1_500_000, $left->negate()->absolute()->inMicroseconds());
        static::assertSame(1_500_000, $left->inMicroseconds());
        static::assertSame(250_000, $right->inMicroseconds());
        static::assertSame(0, Duration::zero()->inMicroseconds());
    }

    #[DataProvider('units')]
    public function test_units_round_to_the_nearest_microsecond(string $unit, float|int $value, int $expected): void
    {
        static::assertSame($expected, Duration::$unit($value)->inMicroseconds());
    }

    /** @return iterable<string, array{string, float|int, int}> */
    public static function units(): iterable
    {
        yield 'microseconds' => ['microseconds', 1, 1];
        yield 'positive fractional millisecond' => ['milliseconds', 0.0006, 1];
        yield 'negative fractional millisecond' => ['milliseconds', -0.0006, -1];
        yield 'fractional second' => ['seconds', 1.000_000_6, 1_000_001];
        yield 'minutes' => ['minutes', 1.5, 90_000_000];
        yield 'hours' => ['hours', 2, 7_200_000_000];
        yield 'days' => ['days', 1, 86_400_000_000];
    }

    /**
     * @param array<string, int> $components
     * @param array{int, int, int, int, float, int} $expected
     */
    #[DataProvider('components')]
    public function test_components_convert_to_a_signed_native_interval(array $components, array $expected): void
    {
        $interval = new Duration(...$components)->toDateInterval();

        static::assertSame($expected, [
            $interval->d,
            $interval->h,
            $interval->i,
            $interval->s,
            $interval->f,
            $interval->invert,
        ]);
    }

    /** @return iterable<string, array{array<string, int>, array{int, int, int, int, float, int}}> */
    public static function components(): iterable
    {
        yield 'all components' => [
            ['microseconds' => 500_000, 'seconds' => 4, 'minutes' => 3, 'hours' => 2, 'days' => 1],
            [1, 2, 3, 4, 0.5, 0],
        ];
        yield 'negative fraction' => [['microseconds' => -250_000], [0, 0, 0, 0, 0.25, 1]];
        yield 'zero defaults' => [[], [0, 0, 0, 0, 0.0, 0]];
    }
}
