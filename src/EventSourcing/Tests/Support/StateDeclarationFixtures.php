<?php

declare(strict_types=1);

namespace Ultra\EventStore\Tests\Support;

use Ultra\Events\Attribute\DomainIdentifier;
use Ultra\Events\Attribute\Event;
use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\Attribute\EventSourcingHandler;
use Ultra\EventSourcedState\Attribute\MatchTag;

#[Event('compiler.no_overlap')]
final readonly class CompilerNoOverlapEvent
{
    public function __construct(
        #[DomainIdentifier('faculty')]
        public string $facultyId,
    ) {}
}

#[Event('compiler.ambiguous')]
final readonly class CompilerAmbiguousEvent
{
    public function __construct(
        #[DomainIdentifier('course')]
        public string $courseId,
        #[DomainIdentifier('student')]
        public string $studentId,
    ) {}
}

#[Event('compiler.single')]
final readonly class CompilerSingleTagEvent
{
    public function __construct(
        #[DomainIdentifier('course')]
        public string $courseId,
    ) {}
}

#[EventSourcedEntity(tags: ['course', 'student'])]
final class CompilerNoOverlapState
{
    #[EventSourcingHandler]
    public function onEvent(CompilerNoOverlapEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course', 'student'])]
final class CompilerAmbiguousState
{
    #[EventSourcingHandler]
    public function onEvent(CompilerAmbiguousEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course', 'student'])]
final class CompilerUnnecessaryMatchTagState
{
    #[EventSourcingHandler]
    #[MatchTag('course')]
    public function onEvent(CompilerSingleTagEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course', 'student'])]
final class CompilerInvalidMatchTagState
{
    #[EventSourcingHandler]
    #[MatchTag('faculty')]
    public function onEvent(CompilerAmbiguousEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course'])]
final class CompilerMissingHandlerAttributeState
{
    #[MatchTag('course')]
    public function onEvent(CompilerSingleTagEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course'])]
final class CompilerMissingTypeHintState
{
    #[EventSourcingHandler]
    public function onEvent(string $event): void {}
}

#[EventSourcedEntity(tags: ['course'])]
final class CompilerDuplicateHandlerState
{
    #[EventSourcingHandler]
    public function onFirst(CompilerSingleTagEvent $event): void {}

    #[EventSourcingHandler]
    public function onSecond(CompilerSingleTagEvent $event): void {}
}

#[Event('compiler.room_day_booked')]
final readonly class CompilerRoomDayBookedEvent
{
    public function __construct(
        #[DomainIdentifier('roomDay')]
        public string $roomDayId,
    ) {}
}

#[Event('compiler.room_day_moved')]
final readonly class CompilerRoomDayMovedEvent
{
    public function __construct(
        #[DomainIdentifier('roomDay')]
        public string $roomDayId,
        #[DomainIdentifier('previousRoomDay')]
        public string $previousRoomDayId,
    ) {}
}

#[EventSourcedEntity(tags: ['roomDay'], aliases: ['previousRoomDay' => 'room'])]
final class CompilerAliasOfUnknownTagState
{
    #[EventSourcingHandler]
    public function onBooked(CompilerRoomDayBookedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['roomDay', 'room'], aliases: ['room' => 'roomDay'])]
final class CompilerAliasShadowingATagState
{
    #[EventSourcingHandler]
    public function onBooked(CompilerRoomDayBookedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['roomDay'], aliases: ['roomDay'])]
final class CompilerAliasListState
{
    #[EventSourcingHandler]
    public function onBooked(CompilerRoomDayBookedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['roomDay'], aliases: ['previousRoomDay' => 'roomDay'])]
final class CompilerAmbiguousAliasState
{
    #[EventSourcingHandler]
    public function onMoved(CompilerRoomDayMovedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['roomDay'], aliases: ['previousRoomDay' => 'roomDay'])]
final class CompilerAliasedRoomDayState
{
    #[EventSourcingHandler]
    public function onBooked(CompilerRoomDayBookedEvent $event): void {}

    #[EventSourcingHandler]
    #[MatchTag('roomDay')]
    #[MatchTag('previousRoomDay')]
    public function onMoved(CompilerRoomDayMovedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['roomDay'], aliases: ['previousRoomDay' => 'roomDay'])]
final class CompilerSameDayMoveState
{
    #[EventSourcingHandler]
    #[MatchTag('previousRoomDay', 'roomDay')]
    public function onMoved(CompilerRoomDayMovedEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course'], scope: ['organization'])]
final class MissingEventScope
{
    #[EventSourcingHandler]
    public function onEvent(CompilerSingleTagEvent $event): void {}
}

#[EventSourcedEntity(tags: ['course'], scope: ['course'])]
final class OverlappingEventScope
{
    #[EventSourcingHandler]
    public function onEvent(CompilerSingleTagEvent $event): void {}
}

#[Event('compiler.tenant_moved')]
final readonly class CompilerTenantMovedEvent
{
    public function __construct(
        #[DomainIdentifier('tenant-id')]
        public string $organization,
        #[DomainIdentifier('tenant_id')]
        public string $tenant,
        #[DomainIdentifier('previousTenant')]
        public string $previousTenant,
    ) {}
}

#[EventSourcedEntity(tags: ['tenant_id'], aliases: ['previousTenant' => 'tenant_id'], scope: ['tenant-id'])]
final class CompilerScopedTenantState
{
    #[EventSourcingHandler]
    #[MatchTag('tenant_id')]
    #[MatchTag('previousTenant')]
    public function onMoved(CompilerTenantMovedEvent $event): void {}
}
