<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StatefulMessageHandling\Violation;

final class InvariantViolationTest extends TestCase
{
    #[DataProvider('violationLists')]
    public function test_violation_reports_preserve_the_list_message_and_cause(array $violations, string $message): void
    {
        $previous = new \RuntimeException('original');
        $exception = new InvariantViolation($violations, $previous);
        static::assertSame($violations, $exception->violations);
        static::assertSame($message, $exception->getMessage());
        static::assertSame($previous, $exception->getPrevious());
    }

    public static function violationLists(): iterable
    {
        yield 'empty' => [[], ''];
        yield 'collected' => [
            [new Violation('first', 'One'), new Violation('second', 'Two')],
            'first: One; second: Two',
        ];
    }
}
