<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Reminder;

use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Send;

#[Command]
final readonly class SetInvoiceReminders
{
    public function __construct(
        public string $invoiceId,
        public bool $enabled,
    ) {}

    /** @return list<ReminderPlan|Send<ReminderDue>|CancelReminder> */
    #[Decision]
    public function change(?ReminderPlan $plan): array
    {
        $next = new ReminderPlan(
            $this->invoiceId,
            ($plan?->generation ?? 0) + 1,
            $this->enabled,
            $plan?->reminders ?? 0,
        );

        return [$next, $next->enabled ? $next->schedule() : new CancelReminder($this->invoiceId)];
    }
}
