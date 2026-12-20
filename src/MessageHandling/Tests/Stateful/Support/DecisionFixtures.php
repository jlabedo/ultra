<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use Symfony\Component\Uid\Uuid;
use Ultra\Events\Attribute\DomainIdentifier as DomainIdentifierAttribute;
use Ultra\Events\Attribute\Event;
use Ultra\Events\Attribute\OccurredAt;
use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\Attribute\EventSourcingHandler;
use Ultra\EventSourcedState\Attribute\MatchTag;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventStore\Event as StoredEvent;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\MappedTable\RowMapping;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;
use Ultra\PersonalData\Reference;
use Ultra\Schema\Attribute\DefineSchema;
use Ultra\Schema\ColumnDefinition;
use Ultra\Schema\ColumnType;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\TableDefinition;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Attribute\StateReader;
use Ultra\StatefulMessageHandling\Exception\InvariantViolation;
use Ultra\StatefulMessageHandling\Violation;
use Ultra\StateStore\Attribute\State;
use Ultra\StateStore\Attribute\StateColumn;
use Ultra\StateStore\Attribute\StateId;

final class DecisionEventBus implements EventBusInterface
{
    /** @var list<object> */
    public array $events = [];

    /** @var list<MessageContext> */
    public array $contexts = [];

    public function publish(object $event, array|MessageContext $context = []): void
    {
        $this->events[] = $event;
        $this->contexts[] = MessageContext::coerce($context);
    }
}

#[Event('decision.notification')]
final readonly class DecisionNotification
{
    public function __construct(
        public string $text,
        #[OccurredAt]
        private \DateTimeImmutable $sentAt = new \DateTimeImmutable(),
    ) {}
}

#[Event('decision.recorded')]
final readonly class DecisionRecorded
{
    public function __construct(
        #[DomainIdentifierAttribute('order')]
        public ?string $orderId,
    ) {}
}

#[Event('decision.delivery_scheduled')]
final readonly class DeliveryScheduled
{
    /** @param Reference<array{street: string}> $address */
    public function __construct(
        #[DomainIdentifierAttribute('order')]
        public string $orderId,
        public Reference $address,
    ) {}
}

#[State(tableId: DecisionSchema::DELIVERIES)]
final readonly class DeliveryState
{
    /** @param Reference<array{street: string}> $address */
    public function __construct(
        #[StateId]
        public string $orderId,
        public Reference $address,
    ) {}
}

#[Event('alias_decision.desk_booked')]
final readonly class AliasDeskBooked
{
    public function __construct(
        #[DomainIdentifierAttribute('day')]
        public string $dayId,
        public string $desk,
    ) {}
}

#[Event('alias_decision.desk_moved')]
final readonly class AliasDeskMoved
{
    public function __construct(
        #[DomainIdentifierAttribute('previousDay')]
        public string $previousDayId,
        #[DomainIdentifierAttribute('day')]
        public string $dayId,
        public string $desk,
    ) {}
}

/**
 * Desks taken on one day. A move is loaded by the day it leaves (through the alias) and by the day it lands on.
 */
#[EventSourcedEntity(tags: ['day'], aliases: ['previousDay' => 'day'])]
final class AliasDayDesksState
{
    /** @var array<string, true> */
    public array $desks = [];

    #[EventSourcingHandler]
    public function onBooked(AliasDeskBooked $event): void
    {
        $this->desks[$event->desk] = true;
    }

    #[EventSourcingHandler]
    #[MatchTag('day')]
    #[MatchTag('previousDay')]
    public function onMoved(AliasDeskMoved $event): void
    {
        if (isset($this->desks[$event->desk]) && $event->previousDayId !== $event->dayId) {
            unset($this->desks[$event->desk]);
        } else {
            $this->desks[$event->desk] = true;
        }
    }
}

/**
 * Books a desk while, between the load and the append, a booking of that desk on the same day is moved to another
 * day: the concurrent event only carries the day as its alias tag.
 */
#[Command]
final readonly class BookAliasDeskWhileAnotherMovesAway
{
    public function __construct(
        public string $dayId,
        public string $desk,
    ) {}

    #[Decision]
    public function decide(AliasDayDesksState $day, EventStore $eventStore): AliasDeskBooked
    {
        $eventStore->append([new StoredEvent(
            eventType: 'alias_decision.desk_moved',
            payload: ['previousDayId' => $this->dayId, 'dayId' => 'elsewhere', 'desk' => 'other-desk'],
            domainIds: ['previousDay' => $this->dayId, 'day' => 'elsewhere'],
        )]);

        return new AliasDeskBooked($this->dayId, $this->desk);
    }
}

#[Event('dependent_binding.member_joined')]
final readonly class DependentMemberJoined
{
    public function __construct(
        #[DomainIdentifierAttribute('member')]
        public string $memberId,
        public string $companyId,
    ) {}
}

#[Event('dependent_binding.seat_taken')]
final readonly class DependentSeatTaken
{
    public function __construct(
        #[DomainIdentifierAttribute('companyMonth')]
        public string $companyMonthId,
        public string $memberId,
    ) {}
}

#[EventSourcedEntity(tags: ['member'])]
final class DependentMemberState
{
    public string $companyId = '';

    #[EventSourcingHandler]
    public function onJoined(DependentMemberJoined $event): void
    {
        $this->companyId = $event->companyId;
    }
}

#[EventSourcedEntity(tags: ['companyMonth'])]
final class DependentSeatsState
{
    public ?string $companyMonthId = null;

    /** @var list<string> */
    public array $memberIds = [];

    #[EventSourcingHandler]
    public function onSeatTaken(DependentSeatTaken $event): void
    {
        $this->companyMonthId = $event->companyMonthId;
        $this->memberIds[] = $event->memberId;
    }
}

#[Command]
final readonly class JoinDependentCompany
{
    public function __construct(
        public string $memberId,
        public string $companyId,
    ) {}

    #[Decision]
    public function decide(DependentMemberState $member): DependentMemberJoined
    {
        return new DependentMemberJoined($this->memberId, $this->companyId);
    }
}

/**
 * One seat per company and month; the company comes from the member.
 */
#[Command]
final readonly class TakeDependentSeat
{
    public function __construct(
        public string $memberId,
        public string $month,
    ) {}

    public function companyMonthId(DependentMemberState $member): string
    {
        return $member->companyId . '@' . $this->month;
    }

    #[Decision]
    public function decide(
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
        DependentMemberState $member,
    ): DependentSeatTaken {
        if ([] !== $seats->memberIds) {
            throw new InvariantViolation([new Violation('seat.taken', sprintf(
                'Seat of %s already taken.',
                $seats->companyMonthId,
            ))]);
        }

        return new DependentSeatTaken($this->companyMonthId($member), $this->memberId);
    }
}

#[Command]
final readonly class DelegateForMember
{
    /** @param object|list<object> $effects */
    public function __construct(
        public string $memberId,
        public object|array $effects,
    ) {}

    #[Decision]
    public function decide(DependentMemberState $member): object|array
    {
        return $this->effects;
    }
}

#[Command]
final readonly class ReserveWhileMemberMoves
{
    #[Decision]
    public function decide(InMemoryEventStore $store): DependentSeatTaken
    {
        $store->append([new StoredEvent(
            'dependent_binding.member_joined',
            ['memberId' => 'ada', 'companyId' => 'globex'],
            ['member' => 'ada'],
        )]);

        return new DependentSeatTaken('acme@2026-09', 'ada');
    }
}

#[Command]
final readonly class TakeDependentSeatForCompany
{
    public function __construct(
        public string $memberId,
        public string $companyId,
        public string $month,
    ) {}

    public function companyMonthId(): string
    {
        return $this->companyId . '@' . $this->month;
    }

    #[Decision]
    public function decide(#[BindTo(method: 'companyMonthId')] DependentSeatsState $seats): DependentSeatTaken
    {
        return new DependentSeatTaken($this->companyMonthId(), $this->memberId);
    }
}

/**
 * Moves the member to another company between the load and the append of its own decision.
 */
#[Command]
final readonly class TakeDependentSeatWhileMemberMoves
{
    public function __construct(
        public string $memberId,
        public string $month,
    ) {}

    public function companyMonthId(DependentMemberState $member): string
    {
        return $member->companyId . '@' . $this->month;
    }

    #[Decision]
    public function decide(
        DependentMemberState $member,
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
        EventStore $eventStore,
    ): DependentSeatTaken {
        $eventStore->append([new StoredEvent(
            eventType: 'dependent_binding.member_joined',
            payload: ['memberId' => $this->memberId, 'companyId' => 'globex'],
            domainIds: ['member' => $this->memberId],
        )]);

        return new DependentSeatTaken($this->companyMonthId($member), $this->memberId);
    }
}

/**
 * Same decision as TakeDependentSeat, bound by convention: the companyMonth tag reads companyMonthId(), a method.
 */
#[Command]
final readonly class TakeDependentSeatByConvention
{
    public function __construct(
        public string $memberId,
        public string $month,
    ) {}

    public function companyMonthId(DependentMemberState $member): string
    {
        return $member->companyId . '@' . $this->month;
    }

    #[Decision]
    public function decide(DependentSeatsState $seats, DependentMemberState $member): DependentSeatTaken
    {
        if ([] !== $seats->memberIds) {
            throw new InvariantViolation([new Violation('seat.taken', sprintf(
                'Seat of %s already taken.',
                $seats->companyMonthId,
            ))]);
        }

        return new DependentSeatTaken($this->companyMonthId($member), $this->memberId);
    }
}

#[Command]
final class DependentBindingConventionClashCommand
{
    public string $companyMonthId = 'acme@2026-09';

    public function companyMonthId(): string
    {
        return 'globex@2026-09';
    }

    #[Decision]
    public function decide(DependentSeatsState $seats): array
    {
        return [];
    }
}

#[Command]
final readonly class DependentBindingConventionMissingCommand
{
    #[Decision]
    public function decide(DependentSeatsState $seats): array
    {
        return [];
    }
}

#[Command]
final readonly class DependentBindingUnknownParameterCommand
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyMonthId(DependentMemberState $someone): string
    {
        return $someone->companyId;
    }

    #[Decision]
    public function decide(
        DependentMemberState $member,
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
    ): array {
        return [];
    }
}

#[Command]
final readonly class DependentBindingNonStateParameterCommand
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyMonthId(\DateTimeImmutable $clock): string
    {
        return $clock->format('Y-m');
    }

    #[Decision]
    public function decide(
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
        \DateTimeImmutable $clock,
    ): array {
        return [];
    }
}

#[Command]
final readonly class DependentBindingTypeMismatchCommand
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyMonthId(DependentSeatsState $member): string
    {
        return '';
    }

    #[Decision]
    public function decide(
        DependentMemberState $member,
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
    ): array {
        return [];
    }
}

#[Command]
final readonly class DependentBindingCycleCommand
{
    public function memberId(DependentSeatsState $seats): string
    {
        return '';
    }

    public function companyMonthId(DependentMemberState $member): string
    {
        return '';
    }

    #[Decision]
    public function decide(
        #[BindTo(method: 'memberId')]
        DependentMemberState $member,
        #[BindTo(method: 'companyMonthId')]
        DependentSeatsState $seats,
    ): array {
        return [];
    }
}

#[Command]
final readonly class DependentBindingMissingMethodCommand
{
    #[Decision]
    public function decide(#[BindTo(method: 'companyMonthId')] DependentSeatsState $seats): array
    {
        return [];
    }
}

#[Command]
final readonly class DependentBindingBothTargetsCommand
{
    public function __construct(
        public string $companyMonthId,
    ) {}

    public function seatsId(): string
    {
        return $this->companyMonthId;
    }

    #[Decision]
    public function decide(#[BindTo('companyMonthId', method: 'seatsId')] DependentSeatsState $seats): array
    {
        return [];
    }
}

#[Command]
final readonly class DependentBindingNoTargetCommand
{
    public function __construct(
        public string $companyMonthId,
    ) {}

    #[Decision]
    public function decide(#[BindTo] DependentSeatsState $seats): array
    {
        return [];
    }
}

#[State(tableId: 'dependent_members')]
final readonly class DependentMemberRow
{
    public function __construct(
        #[StateId(column: 'member_id')]
        public string $memberId,
        #[StateColumn('company_id')]
        public string $companyId,
    ) {}
}

#[State(tableId: 'dependent_companies')]
final readonly class DependentCompanyRow
{
    public function __construct(
        #[StateId(column: 'company_id')]
        public string $companyId,
        #[StateColumn('monthly_minutes')]
        public int $monthlyMinutes,
    ) {}
}

#[State(tableId: 'dependent_usages')]
final readonly class DependentUsageRow
{
    public function __construct(
        #[StateId(column: 'company_month_id')]
        public string $companyMonthId,
        #[StateColumn('used_minutes')]
        public int $usedMinutes,
    ) {}
}

/**
 * Three loading rounds: member, then its company, then the company's usage for the month.
 */
#[Command]
final readonly class ChargeDependentMinutes
{
    public function __construct(
        public string $memberId,
        public string $month,
        public int $minutes,
    ) {}

    public function companyId(DependentMemberRow $member): string
    {
        return $member->companyId;
    }

    public function companyMonthId(DependentCompanyRow $company, DependentMemberRow $member): string
    {
        return $member->companyId . '@' . $this->month;
    }

    /**
     * Bound by convention: each #[StateId] property name (companyId, companyMonthId) is a message method.
     */
    #[Decision]
    public function decide(
        ?DependentUsageRow $usage,
        ?DependentCompanyRow $company,
        ?DependentMemberRow $member,
    ): DependentUsageRow {
        if (null === $member || null === $company) {
            throw new InvariantViolation(array_values(array_filter([
                null === $member ? new Violation('member.missing', 'Member is missing.') : null,
                null === $company ? new Violation('company.missing', 'Company is missing.') : null,
                null === $usage ? new Violation('usage.missing', 'Usage is missing.') : null,
            ])));
        }

        $used = ($usage->usedMinutes ?? 0) + $this->minutes;
        if ($used > $company->monthlyMinutes) {
            throw new InvariantViolation([new Violation('quota.exceeded', sprintf(
                '%s would use %d minutes.',
                $this->companyMonthId($company, $member),
                $used,
            ))]);
        }

        return new DependentUsageRow($this->companyMonthId($company, $member), $used);
    }
}

#[Command]
final readonly class RequireDependentSeatHolder
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyMonthId(DependentMemberState $member): ?string
    {
        return '' === $member->companyId ? null : $member->companyId . '@2026-09';
    }

    public function holderId(DependentSeatsState $seats): string
    {
        return $seats->memberIds[0];
    }

    #[Decision]
    public function decide(
        DependentMemberState $member,
        ?DependentSeatsState $seats,
        #[BindTo(method: 'holderId')]
        DependentMemberState $holder,
    ): void {}
}

#[Query]
final readonly class CountDependentSeats
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyMonthId(DependentMemberState $member): ?string
    {
        return '' === $member->companyId ? null : $member->companyId . '@2026-09';
    }

    #[Handles]
    #[StateReader]
    public function read(DependentMemberState $member, ?DependentSeatsState $seats): ?int
    {
        return null === $seats ? null : count($seats->memberIds);
    }
}

#[Query]
final readonly class GetDependentUsage
{
    public function __construct(
        public string $memberId,
        public string $month,
    ) {}

    public function companyMonthId(DependentMemberRow $member): string
    {
        return $member->companyId . '@' . $this->month;
    }

    #[Handles]
    #[StateReader]
    public function read(
        ?DependentMemberRow $member,
        #[BindTo(method: 'companyMonthId')]
        ?DependentUsageRow $usage,
    ): ?int {
        return $usage?->usedMinutes;
    }
}

#[Command]
final readonly class DependentOnNullableSourceCommand
{
    public function __construct(
        public string $memberId,
    ) {}

    public function companyId(DependentMemberRow $member): string
    {
        return $member->companyId;
    }

    #[Decision]
    public function decide(
        ?DependentMemberRow $member,
        #[BindTo(method: 'companyId')]
        DependentCompanyRow $company,
    ): array {
        return [];
    }
}

#[State(tableId: 'decision_orders')]
final readonly class DecisionOrderState
{
    public function __construct(
        #[StateId(column: 'order_id')]
        public string $orderId,
        #[StateColumn('status')]
        public string $status,
    ) {}

    public function withStatus(string $status): self
    {
        return new self($this->orderId, $status);
    }
}

#[Command]
final readonly class ShipDecisionOrderCommand
{
    public function __construct(
        public string $orderId,
    ) {}

    #[Decision]
    public function decide(DecisionOrderState $order): DecisionOrderState
    {
        return $order->withStatus('shipped');
    }
}

#[Command]
final readonly class ConfirmDecisionOrderCommand
{
    public function __construct(
        public string $orderId,
    ) {}
}

final readonly class ConfirmDecisionOrderHandler
{
    #[Decision]
    public function handle(ConfirmDecisionOrderCommand $command, DecisionOrderState $order): DecisionOrderState
    {
        return $order->withStatus('confirmed');
    }
}

#[Command]
final readonly class CreateDecisionOrderCommand
{
    public function __construct(
        public string $orderId,
    ) {}

    #[Decision]
    public function decide(?DecisionOrderState $order): DecisionOrderState
    {
        if (null !== $order) {
            throw new \LogicException('Order already exists.');
        }

        return new DecisionOrderState($this->orderId, 'pending');
    }
}

#[Query]
final readonly class GetDecisionOrderStatusQuery
{
    public function __construct(
        public string $orderId,
    ) {}

    #[Handles]
    #[StateReader]
    public function handle(?DecisionOrderState $order): ?string
    {
        return $order?->status;
    }
}

final readonly class DecisionAcceptanceId
{
    public function __construct(
        public string $identityId,
        public string $termsId,
    ) {}
}

#[State(tableId: 'decision_acceptances')]
final readonly class DecisionAcceptanceState
{
    public function __construct(
        #[StateId(columns: ['identityId' => 'identity_id', 'termsId' => 'terms_id'])]
        public DecisionAcceptanceId $acceptanceId,
        public string $status,
    ) {}
}

#[State(tableId: 'decision_terms')]
final readonly class DecisionTermsState
{
    public function __construct(
        #[StateId(column: 'terms_id')]
        public string $termsId,
        #[StateColumn('status')]
        public string $status,
    ) {}
}

#[Command]
final readonly class AcceptDecisionTermsCommand
{
    public function __construct(
        public DecisionAcceptanceId $acceptanceId,
    ) {}

    #[Decision]
    public function accept(
        #[BindTo('acceptanceId.termsId')]
        DecisionTermsState $terms,
        ?DecisionAcceptanceState $acceptance,
    ): DecisionAcceptanceState {
        if ('published' !== $terms->status) {
            throw new \LogicException('Terms are not published.');
        }
        if (null !== $acceptance) {
            throw new \LogicException('Acceptance already exists.');
        }

        return new DecisionAcceptanceState($this->acceptanceId, 'accepted');
    }
}

#[Query]
final readonly class GetDecisionTermsStatusQuery
{
    public function __construct(
        public DecisionAcceptanceId $acceptanceId,
    ) {}

    #[Handles]
    #[StateReader]
    public function read(
        #[BindTo('acceptanceId.termsId')]
        DecisionTermsState $terms,
        ?DecisionAcceptanceState $acceptance,
    ): array {
        return [$terms->status, $acceptance?->status];
    }
}

final readonly class NestedCourseReference
{
    public function __construct(
        public string|\Stringable $courseId,
    ) {}
}

#[Command]
final readonly class CreateNestedCourseCommand
{
    public function __construct(
        public NestedCourseReference $reference,
        public string $name,
        public int $maxCapacity,
    ) {}

    #[Decision]
    public function decide(#[BindTo('reference.courseId')] CourseCapacityState $course): array
    {
        if ($course->exists()) {
            throw new \InvalidArgumentException('Course already exists');
        }

        return [new CourseCreated((string) $this->reference->courseId, $this->name, $this->maxCapacity)];
    }
}

#[Command]
final readonly class CreateCourseWithSeparateHandlerCommand
{
    public function __construct(
        public string $courseId,
        public string $name,
        public int $maxCapacity,
    ) {}
}

final readonly class CreateCourseWithSeparateHandler
{
    #[Decision]
    public function handle(CreateCourseWithSeparateHandlerCommand $command, CourseCapacityState $course): array
    {
        return [new CourseCreated($command->courseId, $command->name, $command->maxCapacity)];
    }
}

#[Event('uuid_course.created')]
final readonly class UuidCourseCreated
{
    public function __construct(
        #[DomainIdentifierAttribute('course')]
        public Uuid $courseId,
        public string $name,
    ) {}
}

#[EventSourcedEntity(tags: ['course'])]
final class UuidCourseState
{
    public ?Uuid $courseId = null;
    public ?string $name = null;

    #[EventSourcingHandler]
    public function onCreated(UuidCourseCreated $event): void
    {
        $this->courseId = $event->courseId;
        $this->name = $event->name;
    }
}

#[Command]
final readonly class CreateUuidCourse
{
    public function __construct(
        public Uuid $courseId,
        public string $name,
    ) {}

    #[Decision]
    public function decide(UuidCourseState $course): UuidCourseCreated
    {
        if (null !== $course->courseId) {
            throw new \LogicException('Course already exists.');
        }

        return new UuidCourseCreated($this->courseId, $this->name);
    }
}

#[Command]
final readonly class InspectUuidCourse
{
    public function __construct(
        private Uuid $id,
    ) {}

    public function courseId(): Uuid
    {
        return $this->id;
    }

    #[Decision]
    public function decide(UuidCourseState $course): ?string
    {
        return $course->name;
    }
}

#[Command]
final readonly class InspectBareUuidCourse
{
    public function __construct(
        public Uuid $course,
    ) {}

    #[Decision]
    public function decide(UuidCourseState $state): ?string
    {
        return $state->name;
    }
}

#[Query]
final readonly class IsCourseFull
{
    public function __construct(
        public string $courseId,
    ) {}

    #[Handles]
    #[StateReader]
    public function read(CourseCapacityState $course): bool
    {
        return $course->isFull();
    }
}

#[Command]
final readonly class CompareStoredOrders
{
    public function __construct(
        public string $firstId,
        public string $requiredId,
        public string $lastId,
    ) {}

    #[Decision]
    public function decide(
        #[BindTo('firstId')]
        DecisionOrderState $first,
        #[BindTo('requiredId')]
        DecisionOrderState $required,
        #[BindTo('lastId')]
        ?DecisionOrderState $last,
    ): array {
        return [$first->status, $required->status, $last?->status];
    }
}

#[Command]
final readonly class CompareCourseOrders
{
    public function __construct(
        public string $courseId,
        public string $firstId,
        public string $secondId,
    ) {}

    #[Decision]
    public function decide(
        #[BindTo('firstId')]
        DecisionOrderState $first,
        CourseCapacityState $course,
        #[BindTo('secondId')]
        ?DecisionOrderState $second,
    ): array {
        return [$first->status, $course->exists(), $second?->status];
    }
}

#[Query]
final readonly class ReadOrderForCourse
{
    public function __construct(
        public string $orderId,
        public string $courseId,
    ) {}

    #[Handles]
    #[StateReader]
    public function read(DecisionOrderState $order, CourseCapacityState $course): ?string
    {
        return $course->exists() ? $order->status : null;
    }
}

#[Query]
final readonly class ReadOrderByStateIdConvention
{
    public function __construct(
        public string $orderId,
        public string $order,
    ) {}

    #[Handles]
    #[StateReader]
    public function read(?DecisionOrderState $state): ?string
    {
        return $state?->status;
    }
}

final class DecisionService
{
    public int $calls = 0;

    public function called(): void
    {
        ++$this->calls;
    }
}

#[Command]
final readonly class InspectDecisionWithoutState
{
    public function __construct(
        public mixed $result,
    ) {}

    #[Decision]
    public function decide(): mixed
    {
        return $this->result;
    }
}

#[Command]
final readonly class InspectDecisionCourse
{
    public function __construct(
        public mixed $courseId,
        public mixed $result,
    ) {}

    #[Decision]
    public function decide(CourseCapacityState $course, DecisionService $service): mixed
    {
        $service->called();
        return $this->result;
    }
}

#[Command]
final readonly class InspectDecisionOrder
{
    public function __construct(
        public string $orderId,
        public mixed $result,
    ) {}

    #[Decision]
    public function decide(?DecisionOrderState $order, DecisionService $service): mixed
    {
        $service->called();
        return $this->result;
    }
}

#[Command]
final readonly class InspectMixedDecision
{
    public function __construct(
        public string $courseId,
        public string $orderId,
        public mixed $result,
    ) {}

    #[Decision]
    public function decide(?DecisionOrderState $order, DecisionService $service, CourseCapacityState $course): mixed
    {
        $service->called();
        return $this->result;
    }
}

#[State(tableId: 'product_catalog')]
final readonly class ScopedProduct
{
    public function __construct(
        #[StateId(column: 'id')]
        public string $productId,
        #[StateColumn('tenant')]
        public string $organizationId,
        public string $name,
    ) {}
}

#[Command]
final readonly class RenameScopedProduct
{
    public function __construct(
        public string $productId,
        public string $organizationId,
        public string $name,
    ) {}

    #[Decision]
    public function decide(ScopedProduct $product): ScopedProduct
    {
        return new ScopedProduct($product->productId, $product->organizationId, $this->name);
    }
}

#[Query]
final readonly class ReadScopedProduct
{
    public function __construct(
        public string $productId,
        public string $organizationId,
    ) {}

    #[Handles]
    #[StateReader]
    public function handle(?ScopedProduct $product): ?string
    {
        return $product?->name;
    }
}

#[Query]
final readonly class ReadProductByReference
{
    public function __construct(
        public string $reference,
        public string $tenant,
    ) {}

    #[Handles]
    #[StateReader]
    public function handle(#[BindTo('reference')]
        #[BindTo('tenant', tag: 'organizationId')] ?ScopedProduct $product): ?string
    {
        return $product?->name;
    }
}

#[Command]
final readonly class MissingProductScope
{
    public function __construct(
        public string $productId,
    ) {}

    #[Decision]
    public function decide(ScopedProduct $product): void {}
}

final class DecisionSchema
{
    public const string ORDERS = 'decision_orders';
    public const string DELIVERIES = 'decision_deliveries';
    public const string TERMS = 'decision_terms';
    public const string ACCEPTANCES = 'decision_acceptances';
    public const string DEPENDENT_MEMBERS = 'dependent_members';
    public const string DEPENDENT_COMPANIES = 'dependent_companies';
    public const string DEPENDENT_USAGES = 'dependent_usages';

    #[DefineSchema]
    public static function definition(): SchemaDefinition
    {
        return new SchemaDefinition([
            new TableDefinition(
                'product_catalog',
                name: 'decision_products',
                columns: [
                    new ColumnDefinition('id', type: ColumnType::Text),
                    new ColumnDefinition('tenant', type: ColumnType::Text),
                    new ColumnDefinition('name', type: ColumnType::Text),
                ],
                primaryKey: ['id'],
                attributes: [new RowMapping(scope: ['tenant'])],
            ),
            new TableDefinition(
                self::ORDERS,
                columns: [
                    new ColumnDefinition('order_id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text),
                ],
                primaryKey: ['order_id'],
                attributes: [new RowMapping(protectAbsentKeys: true)],
            ),
            new TableDefinition(
                self::DELIVERIES,
                columns: [
                    new ColumnDefinition('order_id', type: ColumnType::Text),
                    new ColumnDefinition('address', type: ColumnType::Uuid),
                ],
                primaryKey: ['order_id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::TERMS,
                columns: [
                    new ColumnDefinition('terms_id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text),
                ],
                primaryKey: ['terms_id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::ACCEPTANCES,
                columns: [
                    new ColumnDefinition('identity_id', type: ColumnType::Text),
                    new ColumnDefinition('terms_id', type: ColumnType::Text),
                    new ColumnDefinition('status', type: ColumnType::Text),
                ],
                primaryKey: ['identity_id', 'terms_id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::DEPENDENT_MEMBERS,
                columns: [
                    new ColumnDefinition('member_id', type: ColumnType::Text),
                    new ColumnDefinition('company_id', type: ColumnType::Text),
                ],
                primaryKey: ['member_id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::DEPENDENT_COMPANIES,
                columns: [
                    new ColumnDefinition('company_id', type: ColumnType::Text),
                    new ColumnDefinition('monthly_minutes', type: ColumnType::Int32),
                ],
                primaryKey: ['company_id'],
                attributes: [new RowMapping()],
            ),
            new TableDefinition(
                self::DEPENDENT_USAGES,
                columns: [
                    new ColumnDefinition('company_month_id', type: ColumnType::Text),
                    new ColumnDefinition('used_minutes', type: ColumnType::Int32),
                ],
                primaryKey: ['company_month_id'],
                attributes: [new RowMapping()],
            ),
        ]);
    }
}
