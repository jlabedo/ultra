<?php

declare(strict_types=1);

namespace Ultra\Projection\Tests\Support;

use Doctrine\DBAL\Connection;
use Ultra\Events\Attribute\Event as EventAttribute;
use Ultra\EventStore\AppendCondition;
use Ultra\EventStore\Checkpoint;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\LoadResult;
use Ultra\EventStore\StreamQuery;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\Postgres\Future;
use Ultra\Projection\Attribute\Projection;
use Ultra\Projection\Attribute\ProjectionFlush;
use Ultra\Projection\Attribute\ProjectionHandler;
use Ultra\Projection\ProjectionEvent;

#[EventAttribute('student.subscribed')]
final readonly class StudentSubscribed
{
    public function __construct(
        public string $studentId,
        public string $courseId,
    ) {}
}

#[EventAttribute('course.created')]
final readonly class CourseCreatedEvent
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'test_projection', partitionBy: 'courseId')]
final class TestProjectionClass
{
    public bool $initialized = false;

    public int $flushes = 0;

    public bool $reset = false;

    /** @var list<string> */
    public array $handled = [];

    /** @var list<array<array-key, mixed>> */
    public array $courseMetadata = [];

    public int $subscriptionArgumentCount = 0;

    #[ProjectionFlush]
    public function flush(): void
    {
        ++$this->flushes;
    }

    #[ProjectionHandler]
    public function onStudentSubscribed(StudentSubscribed $event): void
    {
        $this->handled[] = 'subscribed:' . $event->studentId;
        $this->subscriptionArgumentCount = func_num_args();
    }

    /** @param array<array-key, mixed> $eventMetadata */
    #[ProjectionHandler]
    public function onCourseCreated(CourseCreatedEvent $event, array $eventMetadata): void
    {
        $this->handled[] = 'created:' . $event->courseId;
        $this->courseMetadata[] = $eventMetadata;
    }
}

#[Projection(name: 'no_flush_projection', partitionBy: 'courseId')]
final class ProjectionWithoutFlush
{
    #[ProjectionHandler]
    public function onStudentSubscribed(StudentSubscribed $event): void {}
}

#[EventAttribute('student.subscribed')]
final readonly class DuplicateStudentSubscribed
{
    public function __construct(
        public string $studentId,
    ) {}
}

final readonly class EventWithoutAttribute
{
    public function __construct(
        public string $courseId,
    ) {}
}

#[Projection(name: 'invalid_builtin_projection', partitionBy: 'courseId')]
final class BuiltinParameterProjection
{
    #[ProjectionHandler]
    public function onInvalid(string $eventType): void {}
}

#[Projection(name: 'invalid_parameter_count_projection', partitionBy: 'courseId')]
final class InvalidParameterCountProjection
{
    #[ProjectionHandler]
    public function onInvalid(StudentSubscribed $event, array $metadata, CourseCreatedEvent $other): void {}
}

#[Projection(name: 'missing_event_parameter_projection', partitionBy: 'courseId')]
final class MissingEventParameterProjection
{
    #[ProjectionHandler]
    public function onInvalid(): void {}
}

#[Projection(name: 'invalid_metadata_type_projection', partitionBy: 'courseId')]
final class InvalidMetadataTypeProjection
{
    #[ProjectionHandler]
    public function onInvalid(StudentSubscribed $event, CourseCreatedEvent $other): void {}
}

#[Projection(name: 'nullable_metadata_projection', partitionBy: 'courseId')]
final class NullableMetadataProjection
{
    #[ProjectionHandler]
    public function onInvalid(StudentSubscribed $event, ?array $metadata): void {}
}

#[Projection(name: 'by_reference_metadata_projection', partitionBy: 'courseId')]
final class ByReferenceMetadataProjection
{
    #[ProjectionHandler]
    public function onInvalid(StudentSubscribed $event, array &$metadata): void {}
}

#[Projection(name: 'variadic_metadata_projection', partitionBy: 'courseId')]
final class VariadicMetadataProjection
{
    #[ProjectionHandler]
    public function onInvalid(StudentSubscribed $event, array ...$metadata): void {}
}

#[Projection(name: 'duplicate_handler_projection', partitionBy: 'courseId')]
final class DuplicateHandlerProjection
{
    #[ProjectionHandler]
    public function onStudentSubscribed(StudentSubscribed $event): void {}

    #[ProjectionHandler]
    public function onDuplicateStudentSubscribed(DuplicateStudentSubscribed $event): void {}
}

#[Projection(name: 'missing_event_attribute_projection', partitionBy: 'courseId')]
final class MissingEventAttributeProjection
{
    #[ProjectionHandler]
    public function onMissingAttribute(EventWithoutAttribute $event): void {}
}

#[Projection(name: 'invalid_flush_projection', partitionBy: 'courseId')]
final class InvalidFlushProjection
{
    #[ProjectionFlush]
    public function flush(string $projectionId): void {}
}

final class CallbackEventStore implements EventStore
{
    use \Ultra\EventStore\LoadsStreamsIndividually;

    public function __construct(
        private readonly EventStore $inner,
        private ?\Closure $beforeLoad = null,
    ) {}

    /** @return Future<LoadResult> */
    public function load(
        StreamQuery $query,
        ?Checkpoint $from = null,
        ?Checkpoint $to = null,
        int $batchSize = 1000,
    ): Future {
        if (null !== $this->beforeLoad) {
            ($this->beforeLoad)();
            $this->beforeLoad = null;
        }

        return $this->inner->load($query, $from, $to, $batchSize);
    }

    public function append(array $events, AppendCondition ...$appendConditions): void
    {
        $this->inner->append($events, ...$appendConditions);
    }
}

#[EventAttribute('runner.course.created')]
final readonly class RunnerCourseCreated
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'tracking_projection', partitionBy: 'courseId')]
final class TrackingProjection
{
    public int $initialized = 0;

    /** @var list<string> */
    public array $applied = [];

    /** @var array<string, string> */
    public array $names = [];

    public int $flushes = 0;

    public int $resets = 0;

    /** @var list<ProjectionEvent> */
    public array $records = [];

    #[ProjectionHandler]
    public function onCourseCreated(RunnerCourseCreated $event, ProjectionEvent $record): void
    {
        $this->records[] = $record;
        $this->applied[] = $event->name;
        $this->names[$event->courseId] = $event->name;
    }

    #[ProjectionFlush]
    public function flush(): void
    {
        ++$this->flushes;
    }
}

#[Projection(name: 'failing_tracking_projection', partitionBy: 'courseId')]
final class FailingTrackingProjection
{
    public int $initialized = 0;

    #[ProjectionHandler]
    public function onCourseCreated(RunnerCourseCreated $event): void
    {
        throw new \RuntimeException('Projection handler failed.');
    }
}

#[EventAttribute('course.created')]
final readonly class RuntimeCourseCreated
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'runtime_projection', partitionBy: 'courseId')]
final class RuntimeProjection
{
    /** @var array<string, string> */
    public array $names = [];

    #[ProjectionHandler]
    public function onCourseCreated(RuntimeCourseCreated $event): void
    {
        $this->names[$event->courseId] = $event->name;
    }
}

#[Projection(name: 'secondary_runtime_projection', partitionBy: 'courseId')]
final class SecondaryRuntimeProjection
{
    #[ProjectionHandler]
    public function onCourseCreated(RuntimeCourseCreated $event): void {}
}

#[EventAttribute('coordinator.course.created')]
final readonly class CoordinatorCourseCreated
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'coordinator_projection', partitionBy: 'courseId')]
final class CoordinatorProjection
{
    /** @var array<string, string> */
    public array $names = [];

    #[ProjectionHandler]
    public function onCourseCreated(CoordinatorCourseCreated $event): void
    {
        $this->names[$event->courseId] = $event->name;
    }
}

final class RecordingMediator implements MediatorInterface
{
    /** @var list<object> */
    public array $messages = [];

    public function send(object $message, array|MessageContext $context = []): mixed
    {
        $this->messages[] = $message;

        return null;
    }
}

#[EventAttribute('message_handling_projection.course_created')]
final readonly class MessageHandlingProjectionCourseCreated
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'message_handling_tracking_projection', partitionBy: 'courseId')]
final class MessageHandlingTrackingProjection
{
    /** @var array<string, string> */
    public array $names = [];

    #[ProjectionHandler]
    public function onCourseCreated(MessageHandlingProjectionCourseCreated $event): void
    {
        $this->names[$event->courseId] = $event->name;
    }
}

#[EventAttribute('projection.stubbed')]
final readonly class StubProjectionEvent {}

#[Projection(name: 'stub_projection', partitionBy: 'id')]
final class StubProjection
{
    #[ProjectionHandler]
    public function onSomething(StubProjectionEvent $event): void {}
}

#[Projection(name: 'other_stub_projection', partitionBy: 'id')]
final class OtherStubProjection
{
    #[ProjectionHandler]
    public function onSomething(StubProjectionEvent $event): void {}
}

#[Projection(name: 'third_stub_projection', partitionBy: 'id')]
final class ThirdStubProjection
{
    #[ProjectionHandler]
    public function onSomething(StubProjectionEvent $event): void {}
}

#[EventAttribute('course.created')]
final readonly class ConcurrencyCourseCreated
{
    public function __construct(
        public string $courseId,
        public string $name,
    ) {}
}

#[Projection(name: 'course_names', partitionBy: 'courseId')]
final class ConcurrencyCourseNamesProjection
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $tableName,
    ) {}

    #[ProjectionHandler]
    public function onCourseCreated(ConcurrencyCourseCreated $event): void
    {
        $this->connection->executeStatement(
            sprintf('INSERT INTO %s (course_id, name) VALUES (?, ?)
                 ON CONFLICT (course_id) DO UPDATE SET name = EXCLUDED.name', $this->tableName),
            [$event->courseId, $event->name],
        );
    }
}
