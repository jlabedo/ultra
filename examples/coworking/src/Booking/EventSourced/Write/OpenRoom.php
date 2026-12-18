<?php

declare(strict_types=1);

namespace App\Booking\EventSourced\Write;

use App\Booking\Domain\Violations;
use App\Booking\EventSourced\Event\RoomOpened;
use App\Booking\EventSourced\State\RoomState;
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
    public function decide(RoomState $room): RoomOpened
    {
        Violations::throwIfAny([
            $room->exists ? new Violation('room.already_opened', 'Room already exists.') : null,
        ]);

        return new RoomOpened($this->roomId, $this->name);
    }
}
