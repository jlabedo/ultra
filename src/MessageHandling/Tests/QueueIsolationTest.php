<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Ultra\InMemory\InMemoryStorage;
use Ultra\MessageHandling\Async\AsyncEnqueueOptions;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Tests\Support\QueueTestCase;
use Ultra\Time\Duration;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class QueueIsolationTest extends QueueTestCase
{
    public function test_pending_envelopes_include_delayed_and_leased_messages_without_changing_their_delivery(): void
    {
        $storage = new InMemoryStorage();
        $queue = new InMemoryQueue(storage: $storage);
        $other = new InMemoryQueue(storage: $storage, name: 'other');
        $later = $this->envelope('later');
        $now = $this->envelope('now');
        $first = $queue->enqueue($later, new AsyncEnqueueOptions(delay: Duration::hours(1)));
        $other->enqueue($this->envelope('other'));
        $second = $queue->enqueue($now);
        $expected = [$first->value => $later, $second->value => $now];

        static::assertSame($expected, $queue->pendingEnvelopes());
        $delivery = $queue->reserve(queues: ['default']);
        static::assertSame($now, $delivery->envelope);
        static::assertSame(1, $delivery->attempts);
        static::assertSame($expected, $queue->pendingEnvelopes());
        $queue->acknowledge($delivery);
        static::assertSame([$first->value => $later], $queue->pendingEnvelopes());
    }

    public function test_queue_names_isolate_reservation_replacement_and_acknowledgement(): void
    {
        $f = $this->fixture('postgres');
        $name = 'other,"queue\\{}';
        $other = $f->peer($f->connection, $name);
        $f->queue->enqueue($this->envelope('default'), new AsyncEnqueueOptions(key: 'refresh', replace: true));
        $id = $other->enqueue($this->envelope('other'), new AsyncEnqueueOptions(key: 'refresh', replace: true));
        static::assertSame(2, $f->count());
        $delivery = $f->queue->reserve(queues: ['NULL', $name]);
        static::assertNotNull($delivery);
        static::assertSame($id->value, $delivery->messageId->value);
        $f->queue->acknowledge($delivery);
        static::assertSame(1, $f->count());
        $default = $f->queue->reserve();
        static::assertNotNull($default);
        static::assertSame('default', $default->envelope->message->value);
    }
}
