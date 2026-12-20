<?php

declare(strict_types=1);

namespace App\Concert\Write;

use App\Concert\State\ConcertState;
use Ultra\Messages\Attribute\Command;
use Ultra\StatefulMessageHandling\Attribute\Decision;

#[Command]
final readonly class ScheduleConcert
{
    public function __construct(
        public string $concertId,
        public string $name,
        public int $capacity,
    ) {}

    #[Decision]
    public function decide(?ConcertState $concert): ConcertState
    {
        if (null !== $concert) {
            throw new \DomainException(sprintf('Concert "%s" already exists.', $this->concertId));
        }
        if ($this->capacity <= 0) {
            throw new \InvalidArgumentException('Capacity must be positive.');
        }

        return new ConcertState($this->concertId, $this->name, $this->capacity, 0);
    }
}
