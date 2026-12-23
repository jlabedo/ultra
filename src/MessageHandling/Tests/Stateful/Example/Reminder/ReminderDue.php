<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Reminder;

use Ultra\Mapper\Attribute\Normalizable;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Send;

#[Command('invoice.reminder-due')]
#[Normalizable]
final readonly class ReminderDue
{
    public function __construct(
        public string $invoiceId,
        public int $generation,
    ) {}

    /** @return list<ReminderPlan|Send<self>> */
    #[Asynchronous('invoice.reminder-due')]
    #[Decision]
    public function record(?ReminderPlan $plan): array
    {
        if (!$plan?->enabled || $this->generation !== $plan->generation) {
            return [];
        }

        $next = new ReminderPlan($this->invoiceId, $plan->generation + 1, true, $plan->reminders + 1);

        return [$next, $next->schedule()];
    }
}
