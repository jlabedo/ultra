<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Reminder;

use Ultra\MessageHandling\Async\ScheduledMessageCanceller;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Command;

#[Command]
final readonly class CancelReminder
{
    public function __construct(
        public string $invoiceId,
    ) {}

    #[Handles]
    public function cancel(ScheduledMessageCanceller $alarms): void
    {
        $alarms->cancel(ReminderPlan::key($this->invoiceId));
    }
}
