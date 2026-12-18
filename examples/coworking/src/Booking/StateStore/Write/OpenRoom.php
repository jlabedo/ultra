<?php

declare(strict_types=1);

namespace App\Booking\StateStore\Write;

use App\Booking\Domain\Violations;
use App\Booking\StateStore\State\RoomState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Violation;

#[Command]
final readonly class OpenRoom
{
    public function __construct(
        public string $roomId,
        public string $name,
    ) {}

    #[Decision]
    public function decide(?RoomState $room): RoomState
    {
        Violations::throwIfAny([
            null !== $room ? new Violation('room.already_opened', 'Room already exists.') : null,
        ]);

        return new RoomState($this->roomId, $this->name);
    }
}
