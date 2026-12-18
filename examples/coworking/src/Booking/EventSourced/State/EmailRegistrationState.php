<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

/** Current claims can be released independently of the membership history. */
#[State(tableId: 'cw_es_member_emails')]
final readonly class EmailRegistrationState
{
    public function __construct(
        #[StateId]
        public string $email,
        public string $memberId,
    ) {}
}
