<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use Ultra\EventSourcedState\Attribute\EventSourcedEntity;
use Ultra\EventSourcedState\Attribute\EventSourcingHandler;
use Ultra\EventSourcedState\Attribute\MatchTag;
use Ultra\EventSourcedState\Tests\Example\Event\StudentSubscribed;
use Ultra\EventSourcedState\Tests\Example\Event\StudentTransferred;
use Ultra\EventSourcedState\Tests\Example\State\CourseStudentActivityState;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;
use Ultra\StatefulMessageHandling\Attribute\BindTo;
use Ultra\StatefulMessageHandling\Attribute\Decision;
use Ultra\StatefulMessageHandling\Attribute\StateReader;

#[EventSourcedEntity(tags: ['course', 'student'], aliases: ['previousCourse' => 'course'])]
final class CourseStudentPairState
{
    public int $subscriptions = 0;
    public int $departures = 0;

    #[EventSourcingHandler]
    #[MatchTag('course', 'student')]
    public function onSubscribed(StudentSubscribed $event): void
    {
        ++$this->subscriptions;
    }

    #[EventSourcingHandler]
    #[MatchTag('previousCourse', 'student')]
    public function onTransferred(StudentTransferred $event): void
    {
        ++$this->departures;
    }
}

#[EventSourcedEntity(tags: ['course'], aliases: ['previousCourse' => 'course'], scope: ['student'])]
final class StudentScopedCourses
{
    public int $changes = 0;

    #[EventSourcingHandler]
    public function onSubscribed(StudentSubscribed $event): void
    {
        ++$this->changes;
    }

    #[EventSourcingHandler]
    #[MatchTag('course')]
    #[MatchTag('previousCourse')]
    public function onTransferred(StudentTransferred $event): void
    {
        ++$this->changes;
    }
}

#[Command]
final readonly class InspectScopedCourses
{
    public function __construct(
        public string $courseId,
        public string $studentId,
    ) {}

    #[Decision]
    public function decide(StudentScopedCourses $courses, CourseStudentActivityState $activity): int
    {
        return $courses->changes;
    }
}

#[Query]
final readonly class ReadScopedCourses
{
    public function __construct(
        public string $courseId,
        public string $studentId,
    ) {}

    #[Handles]
    #[StateReader]
    public function read(StudentScopedCourses $courses): int
    {
        return $courses->changes;
    }
}

#[Command]
final readonly class InspectMultiTagActivity
{
    public function __construct(
        public mixed $courseId,
        public mixed $studentId,
    ) {}

    #[Decision]
    public function decide(CourseStudentActivityState $activity, CourseStudentPairState $pair): array
    {
        return [
            $activity->maxCapacity,
            $activity->studentKnown,
            $activity->subscriptionDelta,
            $pair->subscriptions,
            $pair->departures,
        ];
    }
}

#[Command]
final readonly class InspectBoundMultiTagActivity
{
    public function __construct(
        public NestedCourseReference $reference,
        public string $memberId,
    ) {}

    public function selectedStudent(DependentMemberState $member): string
    {
        return $member->companyId;
    }

    #[Decision]
    public function decide(#[BindTo('reference.courseId', tag: 'course')]
        #[BindTo(
            method: 'selectedStudent',
            tag: 'student',
        )] CourseStudentPairState $pair, DependentMemberState $member): int
    {
        return $pair->subscriptions;
    }
}

#[Command]
final readonly class InspectPartiallyBoundMultiTagActivity
{
    public function __construct(
        public NestedCourseReference $reference,
        private string|\Stringable $selectedStudent,
    ) {}

    public function studentId(): string|\Stringable
    {
        return $this->selectedStudent;
    }

    #[Decision]
    public function decide(#[BindTo('reference.courseId', tag: 'course')] CourseStudentPairState $pair): int
    {
        return $pair->subscriptions;
    }
}

#[Query]
final readonly class ReadMemberActivity
{
    public function __construct(
        public string $courseId,
        public string $memberId,
    ) {}

    public function studentId(DependentMemberState $member): string
    {
        return $member->companyId;
    }

    /** @return array{int, int} */
    #[Handles]
    #[StateReader]
    public function read(
        DependentMemberState $member,
        CourseStudentActivityState $activity,
        CourseStudentPairState $pair,
    ): array {
        return [$activity->subscriptionDelta, $pair->subscriptions];
    }
}

#[Command]
final readonly class InspectDependentMultiTagActivity
{
    public function __construct(
        public string $courseId,
        public string $memberId,
    ) {}

    public function studentId(DependentMemberState $member): ?string
    {
        return '' === $member->companyId ? null : $member->companyId;
    }

    #[Decision]
    public function decide(?CourseStudentPairState $pair, DependentMemberState $member): ?int
    {
        return $pair?->subscriptions;
    }
}

#[Command]
final readonly class SubscribeWhileScopedHistoryChanges
{
    public function __construct(
        public string $courseId,
        public string $studentId,
        public string $otherStudent,
    ) {}

    #[Decision]
    public function decide(StudentScopedCourses $courses, EventStore $store): StudentSubscribed
    {
        $store->append([new Event(
            'student.transferred',
            ['studentId' => $this->otherStudent, 'previousCourseId' => $this->courseId, 'courseId' => 'other'],
            ['student' => $this->otherStudent, 'previousCourse' => $this->courseId, 'course' => 'other'],
        )]);
        return new StudentSubscribed($this->courseId, $this->studentId);
    }
}

#[Command]
final readonly class SubscribeWhileMultiTagHistoryChanges
{
    public function __construct(
        public string $courseId,
        public string $studentId,
        public Event $concurrent,
    ) {}

    #[Decision]
    public function decide(
        CourseStudentActivityState $activity,
        CourseStudentPairState $pair,
        EventStore $store,
    ): StudentSubscribed {
        $store->append([$this->concurrent]);

        return new StudentSubscribed($this->courseId, $this->studentId);
    }
}

#[Command]
final class MultiTagBindingWithoutTag
{
    #[Decision]
    public function decide(#[BindTo('courseId')] CourseStudentPairState $pair): void {}
}

#[Command]
final class MultiTagBindingUnknownTag
{
    #[Decision]
    public function decide(#[BindTo('courseId', tag: 'faculty')] CourseStudentPairState $pair): void {}
}

#[Command]
final class MultiTagBindingAliasTag
{
    #[Decision]
    public function decide(#[BindTo('courseId', tag: 'previousCourse')] CourseStudentPairState $pair): void {}
}

#[Command]
final class MultiTagBindingDuplicateTag
{
    #[Decision]
    public function decide(#[BindTo('courseId', tag: 'course')]
        #[BindTo(method: 'otherCourse', tag: 'course')] CourseStudentPairState $pair): void {}
}

#[Command]
final class MultiTagBindingMissingValue
{
    public string $courseId = 'course';

    #[Decision]
    public function decide(CourseStudentPairState $pair): void {}
}

#[Command]
final class MultiTagBindingCycle
{
    public string $courseId = 'course';

    public function studentId(DependentMemberState $member): string
    {
        return $member->companyId;
    }

    public function memberId(CourseStudentPairState $pair): string
    {
        return 'member';
    }

    #[Decision]
    public function decide(CourseStudentPairState $pair, DependentMemberState $member): void {}
}

#[EventSourcedEntity(tags: [])]
final class UntaggedDecisionState {}

#[Command]
final class InspectUntaggedDecisionState
{
    #[Decision]
    public function decide(UntaggedDecisionState $state): void {}
}

#[Command]
final readonly class InspectSeparateMultiTagActivity
{
    public function __construct(
        public mixed $course,
        public mixed $student,
    ) {}
}

final class InspectSeparateMultiTagActivityHandler
{
    #[Decision]
    public function handle(
        InspectSeparateMultiTagActivity $command,
        CourseStudentActivityState $activity,
        CourseStudentPairState $pair,
    ): array {
        return [
            $activity->maxCapacity,
            $activity->studentKnown,
            $activity->subscriptionDelta,
            $pair->subscriptions,
            $pair->departures,
        ];
    }
}

#[Command]
final readonly class SubscribeDependentPairWhileMemberMoves
{
    public function __construct(
        public string $courseId,
        public string $memberId,
    ) {}

    public function studentId(DependentMemberState $member): string
    {
        return $member->companyId;
    }

    #[Decision]
    public function decide(
        CourseStudentPairState $pair,
        DependentMemberState $member,
        EventStore $store,
    ): StudentSubscribed {
        $store->append([new Event(
            'dependent_binding.member_joined',
            ['memberId' => $this->memberId, 'companyId' => 'grace'],
            ['member' => $this->memberId],
        )]);

        return new StudentSubscribed($this->courseId, $member->companyId);
    }
}

#[Command]
final readonly class InspectBareTagActivity
{
    public function __construct(
        public string $course,
        public string $student,
    ) {}

    #[Decision]
    public function decide(CourseStudentActivityState $activity, CourseStudentPairState $pair): array
    {
        return [
            $activity->maxCapacity,
            $activity->studentKnown,
            $activity->subscriptionDelta,
            $pair->subscriptions,
            $pair->departures,
        ];
    }
}

#[Command]
class ClashingTagProperties
{
    public string $course = 'same';
    public string $courseId = 'same';
    public string $studentId = 'ada';

    #[Decision]
    public function decide(CourseStudentPairState $pair): void {}
}

#[Command]
final class ClashingTagPropertyAndMethod
{
    public string $course = 'same';
    public string $studentId = 'ada';

    public function courseId(): string
    {
        return 'same';
    }

    #[Decision]
    public function decide(CourseStudentPairState $pair): void {}
}

#[Command]
class ClashingTagCandidates
{
    public string $course = 'bare';
    public string $courseId = 'suffix';
    public string $studentId = 'ada';

    public function courseId(): string
    {
        return 'method';
    }

    #[Decision]
    public function decide(CourseStudentPairState $pair): int
    {
        return $pair->subscriptions;
    }
}

#[Command]
final class BindBareTagProperty extends ClashingTagCandidates
{
    #[Decision]
    public function decide(#[BindTo('course', tag: 'course')] CourseStudentPairState $pair): int
    {
        return $pair->subscriptions;
    }
}

#[Command]
final class BindSuffixedTagProperty extends ClashingTagCandidates
{
    #[Decision]
    public function decide(#[BindTo('courseId', tag: 'course')] CourseStudentPairState $pair): int
    {
        return $pair->subscriptions;
    }
}

#[Command]
final class BindTagMethod extends ClashingTagCandidates
{
    #[Decision]
    public function decide(#[BindTo(method: 'courseId', tag: 'course')] CourseStudentPairState $pair): int
    {
        return $pair->subscriptions;
    }
}
