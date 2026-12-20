<?php

declare(strict_types=1);

namespace App\Concert\State;

use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateId;

/**
 * The venue settings view of the SAME `concerts` row: it maps only `capacity`.
 *
 * Reading through it is fine. Writing through it is the problem this example shows: a decision using
 * it can neither check `seats_sold <= capacity` nor detect a concurrent sale, because `seats_sold`
 * is not observed and therefore not part of its flush condition.
 */
#[State(tableId: 'concerts')]
final readonly class CapacityState
{
    public function __construct(
        #[StateId]
        public string $concertId,
        public int $capacity,
    ) {}

    public function withCapacity(int $capacity): self
    {
        return new self($this->concertId, $capacity);
    }
}
