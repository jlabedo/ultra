<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\Time\Duration;
use Ultra\Time\Instant;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class QueueSchedulingTest extends QueueTestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function schedules(): iterable
    {
        foreach (self::backends() as $backend => [$implementation]) {
            yield $backend . ' relative' => [$implementation, false];
            yield $backend . ' absolute' => [$implementation, true];
        }
    }

    #[DataProvider('schedules')]
    public function test_scheduled_messages_become_available_at_the_requested_time(
        string $backend,
        bool $absolute,
    ): void {
        $f = $this->fixture($backend);
        $options = $absolute
            ? new AsyncEnqueueOptions(availableAt: Instant::parse('2026-01-01T01:00:10+01:00'))
            : new AsyncEnqueueOptions(delay: Duration::seconds(10));
        $f->queue->enqueue($this->envelope('scheduled'), $options);
        static::assertNull($f->queue->reserve());
        $f->clock->sleep(Duration::seconds(9));
        static::assertNull($f->queue->reserve());
        $f->clock->sleep(Duration::seconds(1));
        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        static::assertSame('scheduled', $delivery->envelope->message->value);
    }

    #[DataProvider('backends')]
    public function test_release_can_delay_redelivery(string $backend): void
    {
        $f = $this->fixture($backend);
        $f->queue->enqueue($this->envelope('retry'));
        $delivery = $f->queue->reserve();
        static::assertNotNull($delivery);
        $f->queue->release($delivery, Duration::seconds(20));
        static::assertNull($f->queue->reserve());
        $f->clock->sleep(Duration::seconds(20));
        $retry = $f->queue->reserve();
        static::assertNotNull($retry);
        static::assertSame($delivery->messageId->value, $retry->messageId->value);
        static::assertSame(2, $retry->attempts);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): iterable
    {
        yield 'relative and absolute' => [
            ['delay' => Duration::seconds(10), 'availableAt' => Instant::parse('2026-01-01T00:00:00Z')],
            'cannot define both delay and availableAt',
        ];
        yield 'empty key' => [['key' => ''], 'key must be null or a non-empty string'];
        yield 'replacement without key' => [['replace' => true], 'replacement requires a key'];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidOptions')]
    public function test_invalid_enqueue_options_are_rejected(array $options, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new AsyncEnqueueOptions(...$options);
    }
}
