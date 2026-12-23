<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests\Example\Reminder;

use Ultra\MessageHandling\Async\AsyncDispatch;
use Ultra\StatefulMessageHandling\Send;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;
use Ultra\Time\Duration;

#[State(tableId: 'invoice_reminders')]
final readonly class ReminderPlan
{
    public function __construct(
        #[StateId]
        public string $invoiceId,
        public int $generation,
        public bool $enabled,
        public int $reminders,
    ) {}

    public static function key(string $invoiceId): string
    {
        return 'invoice-reminder:' . $invoiceId;
    }

    /** @return Send<ReminderDue> */
    public function schedule(): Send
    {
        return new Send(
            new ReminderDue($this->invoiceId, $this->generation),
            AsyncDispatch::delayedBy(Duration::hours(24), key: self::key($this->invoiceId), replace: true)->asContext(),
        );
    }
}
