<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use Ultra\InMemory\InMemoryStorage;
use Ultra\InMemory\InMemoryTransactionManager;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MessageHandling\Async\InMemoryQueue;
use Ultra\MessageHandling\Async\QueueWorker;
use Ultra\MessageHandling\QueueExtension;
use Ultra\StatefulMessageHandling\Tests\Example\Reminder\CancelReminder;
use Ultra\StatefulMessageHandling\Tests\Example\Reminder\ReminderDue;
use Ultra\StatefulMessageHandling\Tests\Example\Reminder\ReminderPlan;
use Ultra\StatefulMessageHandling\Tests\Example\Reminder\ReminderSchema;
use Ultra\StatefulMessageHandling\Tests\Example\Reminder\SetInvoiceReminders;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\Testing\UltraLightContainer;
use Ultra\Time\ClockInterface;
use Ultra\Time\Duration;
use Ultra\Time\StatickClock;
use Ultra\Transaction\TransactionManager;
use Ultra\UnitOfWork\Exception\ConcurrencyException;
use Ultra\UnitOfWork\UnitOfWork;
use Ultra\UnitOfWork\UnitOfWorkExtension;

final class ReminderTest extends DecisionTestCase
{
    public function test_a_stale_delivery_cannot_advance_a_rescheduled_or_cancelled_reminder(): void
    {
        $app = $this->reminders();
        $bus = $app->get('test.mediator');
        $worker = $app->get(QueueWorker::class);
        $clock = $app->get(ClockInterface::class);
        $queue = $app->get('test.queue');
        $states = $app->get('test.state_store');

        $bus->send(new SetInvoiceReminders('a', true));
        $clock->sleep(Duration::hours(24));
        $old = $queue->reserve();
        self::assertNotNull($old);
        $bus->send(new SetInvoiceReminders('a', true));
        // Deliver a copy of the old envelope after its lease was invalidated.
        $queue->enqueue($old->envelope);
        self::assertSame(1, $worker->drain());
        self::assertEquals(new ReminderPlan('a', 2, true, 0), $states->load(ReminderPlan::class, 'a'));
        self::assertSame(1, $queue->count());

        $clock->sleep(Duration::hours(24));
        self::assertSame(1, $worker->drain());
        self::assertEquals(new ReminderPlan('a', 3, true, 1), $states->load(ReminderPlan::class, 'a'));
        $clock->sleep(Duration::hours(24));
        $leased = $queue->reserve();
        self::assertNotNull($leased);
        $bus->send(new SetInvoiceReminders('a', false));
        self::assertSame(0, $queue->count());
        $queue->enqueue($leased->envelope);
        self::assertSame(1, $worker->drain());
        self::assertSame(0, $queue->count());
        self::assertEquals(new ReminderPlan('a', 4, false, 1), $states->load(ReminderPlan::class, 'a'));
    }

    public function test_cancellation_committed_after_the_worker_read_prevents_its_rearm_at_flush(): void
    {
        $database = new InMemoryRowDatabase();
        $storage = new InMemoryStorage();
        $worker = $this->reminders($database, $storage);
        $customer = $this->reminders($database, $storage);
        $worker->get('test.mediator')->send(new SetInvoiceReminders('a', true));
        $worker->get(ClockInterface::class)->sleep(Duration::hours(24));

        try {
            $worker->get('test.work')->run(static function () use ($worker, $customer): void {
                self::assertTrue($worker->get(QueueWorker::class)->processOne());
                $customer->get('test.mediator')->send(new SetInvoiceReminders('a', false));
            });
            self::fail('The stale reminder must conflict before its next occurrence can be queued.');
        } catch (ConcurrencyException) {
            self::assertSame(0, $worker->get('test.queue')->count());
            self::assertEquals(
                new ReminderPlan('a', 2, false, 0),
                $customer->get('test.state_store')->load(ReminderPlan::class, 'a'),
            );
        }
    }

    private function reminders(
        InMemoryRowDatabase $database = new InMemoryRowDatabase(),
        InMemoryStorage $storage = new InMemoryStorage(),
    ): UltraLightContainer {
        return $this
            ->application([
                ReminderSchema::class,
                ReminderPlan::class,
                SetInvoiceReminders::class,
                CancelReminder::class,
                ReminderDue::class,
            ], database: $database)
            ->withBundle(new UnitOfWorkExtension(), new QueueExtension())
            ->withService(new StatickClock(new \DateTimeImmutable('2026-01-01T00:00:00Z')), ClockInterface::class)
            ->withService($storage)
            ->withService(new InMemoryTransactionManager($storage, $database), TransactionManager::class)
            ->withAlias('test.queue', InMemoryQueue::class)
            ->withAlias('test.work', UnitOfWork::class)
            ->boot();
    }
}
