<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Uid\Uuid;
use Ultra\Container\ContainerExtension;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState;
use Ultra\EventStore\DomainIdentifier;
use Ultra\EventStore\EventStore;
use Ultra\EventStore\EventStoreUnitOfWork;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\EventStore\Tests\Support\MutableDomainId;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreams;
use Ultra\EventStore_Postgres\PostgresEventStoreQueryStreamsSchema;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\MappedTableAdapter;
use Ultra\MappedTable\MappedTableUnitOfWork;
use Ultra\MappedTable\PostgresMappedTableAdapter;
use Ultra\MappedTable\RowMapping;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling_Compiler\DefaultMessageDeclarations;
use Ultra\MessageHandling_Compiler\MessageRouterCompilerPass;
use Ultra\Postgres\Future;
use Ultra\Postgres\Session;
use Ultra\Postgres\SessionDecorator;
use Ultra\Schema\SchemaDefinition;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\Schema\TableDefinition;
use Ultra\StatefulMessageHandling\Tests\Example\Command\CreateCourseCommand;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;
use Ultra\StateStore\Exception\StateNotFoundException;
use Ultra\StateStore\StateDeclarations;
use Ultra\StateStore_Bundle\StateStoreExtension;
use Ultra\Testing\PostgresTestSupport;
use Ultra\Testing\UltraLight;
use Ultra\Testing\UltraLightContainer;

final class StateInjectionTest extends DecisionTestCase
{
    #[DataProvider('multiTagHandlerOrganizations')]
    public function test_multi_tag_states_replay_independent_combined_and_alias_groups_from_the_shared_round(string $commandClass): void
    {
        $commands = [$commandClass, InspectPartiallyBoundMultiTagActivity::class];
        if (InspectSeparateMultiTagActivity::class === $commandClass) {
            $commands[] = InspectSeparateMultiTagActivityHandler::class;
        }
        $container = $this->multiTagApplication(...$commands)->boot();
        $mediator = $container->get('test.mediator');
        static::assertSame([0, false, 0, 0, 0], $mediator->send(new $commandClass('course', 'ada')));
        $container->get(InMemoryEventStore::class)->append([
            new \Ultra\EventStore\Event(
                'course.created',
                ['courseId' => 'course', 'name' => 'Math', 'maxCapacity' => 12],
                ['course' => 'course'],
            ),
            new \Ultra\EventStore\Event(
                'course.created',
                ['courseId' => 'other', 'name' => 'Other', 'maxCapacity' => 99],
                ['course' => 'other'],
            ),
            new \Ultra\EventStore\Event('student.enrolled', ['studentId' => 'ada'], ['student' => 'ada']),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'ada'],
                ['course' => 'course', 'student' => 'ada'],
            ),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => 'grace'],
                ['course' => 'course', 'student' => 'grace'],
            ),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'other', 'studentId' => 'ada'],
                ['course' => 'other', 'student' => 'ada'],
            ),
            new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'other', 'studentId' => 'grace'],
                ['course' => 'other', 'student' => 'grace'],
            ),
            new \Ultra\EventStore\Event(
                'student.transferred',
                ['studentId' => 'ada', 'previousCourseId' => 'course', 'courseId' => 'other'],
                ['student' => 'ada', 'previousCourse' => 'course', 'course' => 'other'],
            ),
        ]);

        static::assertSame([12, true, 3, 1, 1], $mediator->send(new $commandClass('course', 'ada')));
        static::assertSame(
            1,
            $mediator->send(
                new InspectPartiallyBoundMultiTagActivity(
                    new NestedCourseReference(new MutableDomainId('course')),
                    new MutableDomainId('ada'),
                ),
            ),
        );
    }

    public function test_scope_filters_every_alias_branch_even_when_another_state_loads_the_event(): void
    {
        $container = $this->multiTagApplication(
            InspectScopedCourses::class,
            ReadScopedCourses::class,
            StudentScopedCourses::class,
        )->boot();
        $events = [];
        foreach (['ada', 'grace'] as $student) {
            $events[] = new \Ultra\EventStore\Event(
                'student.subscribed',
                ['studentId' => $student, 'courseId' => 'c'],
                ['course' => 'c', 'student' => $student],
            );
            foreach ([['c', 'd'], ['d', 'c']] as [$from, $to]) {
                $events[] = new \Ultra\EventStore\Event(
                    'student.transferred',
                    ['studentId' => $student, 'previousCourseId' => $from, 'courseId' => $to],
                    ['course' => $to, 'previousCourse' => $from, 'student' => $student],
                );
            }
        }
        $container->get(InMemoryEventStore::class)->append($events);
        $mediator = $container->get('test.mediator');
        static::assertSame(3, $mediator->send(new InspectScopedCourses('c', 'ada')));
        static::assertSame(3, $mediator->send(new ReadScopedCourses('c', 'ada')));
        static::assertSame(0, $mediator->send(new ReadScopedCourses('c', 'other')));
    }

    public static function multiTagHandlerOrganizations(): iterable
    {
        yield 'self handler' => [InspectMultiTagActivity::class];
        yield 'bare tag properties on self handler' => [InspectBareTagActivity::class];
        yield 'separate handler' => [InspectSeparateMultiTagActivity::class];
    }

    #[DataProvider('explicitConventionBindings')]
    public function test_explicit_bindings_select_among_all_conventional_candidates(
        string $commandClass,
        int $expected,
    ): void {
        $container = $this->multiTagApplication($commandClass)->boot();
        $events = [];
        foreach (['bare' => 2, 'suffix' => 1, 'method' => 3] as $courseId => $count) {
            for ($index = 0; $index < $count; ++$index) {
                $events[] = new \Ultra\EventStore\Event(
                    'student.subscribed',
                    ['courseId' => $courseId, 'studentId' => 'ada'],
                    ['course' => $courseId, 'student' => 'ada'],
                );
            }
        }
        $container->get(InMemoryEventStore::class)->append($events);

        static::assertSame($expected, $container->get('test.mediator')->send(new $commandClass()));
    }

    public static function explicitConventionBindings(): iterable
    {
        yield 'bare property' => [BindBareTagProperty::class, 2];
        yield 'suffixed property' => [BindSuffixedTagProperty::class, 1];
        yield 'method' => [BindTagMethod::class, 3];
    }

    #[DataProvider('invalidMultiTagIds')]
    public function test_each_multi_tag_identifier_is_validated_before_loading(string $tag): void
    {
        $container = $this->multiTagApplication(InspectMultiTagActivity::class)->boot();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf(
            'Id of state parameter "activity" for tag "%s" must be string or Stringable, got int.',
            $tag,
        ));
        $container->get('test.mediator')->send(
            new InspectMultiTagActivity('course' === $tag ? 42 : 'course', 'student' === $tag ? 42 : 'ada'),
        );
    }

    public static function invalidMultiTagIds(): iterable
    {
        yield 'first tag' => ['course'];
        yield 'second tag' => ['student'];
    }

    public function test_uuid_identifiers_route_events_and_replay_states_through_properties_and_methods(): void
    {
        $container = $this->application([
            CreateUuidCourse::class,
            InspectUuidCourse::class,
            InspectBareUuidCourse::class,
            UuidCourseState::class,
        ], [UuidCourseCreated::class])->boot();
        $mediator = $container->get('test.mediator');
        $id = Uuid::fromString('12345678-1234-4234-8234-123456789abc');

        static::assertNull($mediator->send(new InspectUuidCourse($id)));
        static::assertNull($mediator->send(new InspectBareUuidCourse($id)));
        static::assertEquals(new UuidCourseCreated($id, 'Math'), $mediator->send(new CreateUuidCourse($id, 'Math')));
        $events = $container
            ->get(InMemoryEventStore::class)
            ->load(StreamQuery::forStream(new DomainIdentifier('course', $id)))
            ->await()
            ->events;
        static::assertCount(1, $events);
        static::assertSame(['course' => (string) $id], $events[0]->domainIds);
        static::assertSame(['courseId' => (string) $id, 'name' => 'Math'], $events[0]->payload);
        static::assertSame('Math', $mediator->send(new InspectUuidCourse(Uuid::fromString((string) $id))));
        static::assertSame('Math', $mediator->send(new InspectBareUuidCourse(Uuid::fromString((string) $id))));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Course already exists.');
        $mediator->send(new CreateUuidCourse($id, 'Other'));
    }

    public function test_custom_stringable_bindings_select_the_same_state_as_strings(): void
    {
        $container = $this->courseApplication(CreateNestedCourseCommand::class)->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new CreateCourseCommand('course', 'Math', 12));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Course already exists');
        $mediator->send(
            new CreateNestedCourseCommand(new NestedCourseReference(new MutableDomainId('course')), 'Other', 5),
        );
    }

    #[DataProvider('invalidEventStateIds')]
    public function test_non_string_event_state_bindings_fail_with_the_parameter_and_type(mixed $id): void
    {
        $container = $this->inspectedApplication('events')->boot();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(sprintf(
            'Id of state parameter "course" for tag "course" must be string or Stringable, got %s.',
            get_debug_type($id),
        ));
        $container->get('test.mediator')->send(new InspectDecisionCourse($id, null));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidEventStateIds(): iterable
    {
        yield 'null' => [null];
        yield 'integer' => [42];
        yield 'boolean' => [false];
        yield 'float' => [1.5];
        yield 'array' => [['course']];
        yield 'object without Stringable' => [new \stdClass()];
    }

    #[DataProvider('handlerOrganizations')]
    public function test_loaded_states_are_injected_into_self_and_separate_handlers(
        string $family,
        bool $separate,
    ): void {
        if ('events' === $family) {
            $container = $this->courseApplication(
                CreateCourseWithSeparateHandlerCommand::class,
                CreateCourseWithSeparateHandler::class,
            )->boot();
            $command = $separate
                ? new CreateCourseWithSeparateHandlerCommand('course', 'Math', 12)
                : new CreateCourseCommand('course', 'Math', 12);
            static::assertEquals(
                [new CourseCreated('course', 'Math', 12)],
                $container->get('test.mediator')->send($command),
            );
            static::assertSame(
                'Math',
                $container
                    ->get(InMemoryEventStore::class)
                    ->load(StreamQuery::forStream(new DomainIdentifier('course', 'course')))
                    ->await()
                    ->events[0]->payload['name'],
            );
            $this->expectException(\InvalidArgumentException::class);
            $container->get('test.mediator')->send(new CreateCourseCommand('course', 'Other', 5));
        } else {
            $container = $this->storedApplication(
                ShipDecisionOrderCommand::class,
                ConfirmDecisionOrderCommand::class,
                ConfirmDecisionOrderHandler::class,
            )->boot();
            $container->get(InMemoryRowDatabase::class)->seedRow('decision_orders', 'order_id', [
                'order_id' => 'order',
                'status' => 'paid',
            ]);
            $command = $separate ? new ConfirmDecisionOrderCommand('order') : new ShipDecisionOrderCommand('order');
            $expected = new DecisionOrderState('order', $separate ? 'confirmed' : 'shipped');
            static::assertEquals($expected, $container->get('test.mediator')->send($command));
            static::assertEquals(
                $expected,
                $container->get('test.state_store')->load(DecisionOrderState::class, 'order')->await(),
            );
        }
    }

    public static function handlerOrganizations(): iterable
    {
        yield 'event-sourced self' => ['events', false];
        yield 'event-sourced separate' => ['events', true];
        yield 'stored self' => ['stored', false];
        yield 'stored separate' => ['stored', true];
    }

    #[DataProvider('nestedBindings')]
    public function test_nested_properties_bind_the_requested_identity(string $kind): void
    {
        if ('events' === $kind) {
            $container = $this->courseApplication(CreateNestedCourseCommand::class)->boot();
            static::assertEquals(
                [new CourseCreated('nested', 'Math', 12)],
                $container->get('test.mediator')->send(
                    new CreateNestedCourseCommand(new NestedCourseReference('nested'), 'Math', 12),
                ),
            );
        } else {
            $container = $this->storedApplication(
                AcceptDecisionTermsCommand::class,
                GetDecisionTermsStatusQuery::class,
            )->boot();
            $container->get(InMemoryRowDatabase::class)->seedRow('decision_terms', 'terms_id', [
                'terms_id' => 'terms',
                'status' => 'published',
            ]);
            $id = new DecisionAcceptanceId('identity', 'terms');
            if ('reader' === $kind) {
                $container->get('test.mediator')->send(new AcceptDecisionTermsCommand($id));
                $this->flush($container);
            }
            $command = 'reader' === $kind ? new GetDecisionTermsStatusQuery($id) : new AcceptDecisionTermsCommand($id);
            static::assertEquals(
                'reader' === $kind ? ['published', 'accepted'] : new DecisionAcceptanceState($id, 'accepted'),
                $container->get('test.mediator')->send($command),
            );
            static::assertEquals(
                new DecisionAcceptanceState($id, 'accepted'),
                $container
                    ->get('test.state_store')
                    ->load(DecisionAcceptanceState::class, new DecisionAcceptanceId('identity', 'terms'))
                    ->await(),
            );
            if ('reader' === $kind) {
                static::assertFalse($container->get('test.state_tables')->hasPendingChanges());
            }
        }
    }

    public static function nestedBindings(): iterable
    {
        yield 'event-sourced decision' => ['events'];
        yield 'stored decision and composite identity' => ['stored'];
        yield 'stored reader' => ['reader'];
    }

    public function test_nullable_stored_states_allow_creation_and_readers_do_not_prepare_writes(): void
    {
        $container = $this->storedApplication(
            CreateDecisionOrderCommand::class,
            GetDecisionOrderStatusQuery::class,
        )->boot();
        $mediator = $container->get('test.mediator');
        static::assertNull($mediator->send(new GetDecisionOrderStatusQuery('order')));
        static::assertFalse($container->get('test.state_tables')->hasPendingChanges());
        static::assertEquals(
            new DecisionOrderState('order', 'pending'),
            $mediator->send(new CreateDecisionOrderCommand('order')),
        );
        $this->flush($container);
        static::assertSame('pending', $mediator->send(new GetDecisionOrderStatusQuery('order')));
        static::assertFalse($container->get('test.state_tables')->hasPendingChanges());
    }

    public static function compilationOrders(): iterable
    {
        yield 'routing before storage' => [false];
        yield 'routing after storage' => [true];
    }

    /** @return UltraLight<UltraLightContainer> */
    private function scopedApplication(bool $routeAfterStorage, string ...$handlers): UltraLight
    {
        $app = $this->storedApplication(ScopedProduct::class, ...$handlers);
        if (!$routeAfterStorage) {
            return $app;
        }

        return $app->withExtension(new class implements ContainerExtension {
            public function build(ContainerBuilder $container): void
            {
                $config = $container->getCompilerPassConfig();
                $passes = [];
                $routing = [];
                foreach ($config->getBeforeOptimizationPasses() as $pass) {
                    if ($pass instanceof MessageRouterCompilerPass || $pass instanceof DefaultMessageDeclarations) {
                        $routing[] = $pass;
                        continue;
                    }
                    $passes[] = $pass;
                }
                $config->setBeforeOptimizationPasses([...$passes, ...$routing]);
            }
        });
    }

    #[DataProvider('compilationOrders')]
    public function test_decisions_and_readers_bind_the_mapped_scope_and_share_pending_changes(bool $late): void
    {
        $container = $this->scopedApplication($late, RenameScopedProduct::class, ReadScopedProduct::class)->boot();
        static::assertFalse($container->has(StateDeclarations::class));
        $store = $container->get('test.state_store');
        $mediator = $container->get('test.mediator');
        $store->save(new ScopedProduct('p', 'one', 'before'));
        $this->flush($container);
        static::assertNull($mediator->send(new ReadScopedProduct('p', 'two')));
        static::assertFalse($container->get('test.state_tables')->hasPendingChanges());
        $mediator->send(new RenameScopedProduct('p', 'one', 'after'));
        static::assertSame('after', $mediator->send(new ReadScopedProduct('p', 'one')));
        static::assertNull($mediator->send(new ReadScopedProduct('p', 'two')));
        $this->flush($container);
        static::assertSame('after', $mediator->send(new ReadScopedProduct('p', 'one')));
        $this->expectException(StateNotFoundException::class);
        $mediator->send(new RenameScopedProduct('p', 'two', 'wrong'));
    }

    public function test_explicit_scope_binding_preserves_the_unqualified_id_override(): void
    {
        $container = $this->storedApplication(ScopedProduct::class, ReadProductByReference::class)->boot();
        $container->get('test.state_store')->save(new ScopedProduct('p', 'one', 'selected'));
        $mediator = $container->get('test.mediator');
        static::assertSame('selected', $mediator->send(new ReadProductByReference('p', 'one')));
        static::assertNull($mediator->send(new ReadProductByReference('p', 'two')));
    }

    #[DataProvider('compilationOrders')]
    public function test_missing_scope_fails_when_compiling_decisions(bool $late): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('organizationId');
        $this->scopedApplication($late, MissingProductScope::class)->boot();
    }

    public function test_changing_a_table_scope_after_binding_the_handler_fails_compilation(): void
    {
        $app = $this->scopedApplication(false, ReadScopedProduct::class)->withExtension(new class implements
            ContainerExtension,
            CompilerPassInterface {
            public function build(ContainerBuilder $container): void
            {
                $container->addCompilerPass($this, priority: -2);
            }

            public function process(ContainerBuilder $container): void
            {
                $schema = SchemaExtension::compiledSchema($container);
                $tables = $schema->tables;
                foreach ($tables as $index => $table) {
                    if ('product_catalog' !== $table->id) {
                        continue;
                    }
                    $tables[$index] = new TableDefinition(
                        $table->id,
                        $table->name,
                        $table->columns,
                        primaryKey: $table->primaryKey,
                        attributes: [new RowMapping()],
                    );
                }
                $container->setParameter(SchemaExtension::COMPILED_SCHEMA, [new SchemaDefinition($tables)]);
            }
        });

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Scope of table "product_catalog" changed during compilation.');
        $app->boot();
    }

    public function test_reader_and_decisions_fold_the_final_page_and_guard_the_full_history(): void
    {
        $container = $this->courseApplication(IsCourseFull::class)->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new CreateCourseCommand('course', 'Math', 1000));
        $events = [];
        for ($index = 0; $index < 1000; ++$index) {
            $events[] = new \Ultra\EventStore\Event(
                'student.subscribed',
                ['courseId' => 'course', 'studentId' => (string) $index],
                ['course' => 'course', 'student' => (string) $index],
            );
        }
        $container->get(InMemoryEventStore::class)->append($events);

        static::assertTrue($mediator->send(new IsCourseFull('course')));
        static::assertFalse($mediator->send(new IsCourseFull('other')));

        try {
            $mediator->send(new Example\Command\SubscribeStudentToCourseCommand('course', 'late'));
            static::fail('The last subscription filled the course.');
        } catch (\Ultra\StatefulMessageHandling\Exception\InvariantViolation $e) {
            static::assertSame('course.full', $e->violations[0]->code);
        }
        // Both states need the second page. The final checkpoint must allow a legitimate append.
        $mediator->send(new Example\Command\UnsubscribeStudentFromCourseCommand('course', '999'));
        static::assertFalse($mediator->send(new IsCourseFull('course')));
    }

    public function test_message_completion_reports_unobserved_sql_errors_and_preserves_handler_failures(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            static::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run PostgreSQL decisions.');
        }
        $session = new \Ultra\Postgres\Connection($dsn);
        $mediator = $this
            ->storedApplication(InspectDecisionWithoutState::class, ShipDecisionOrderCommand::class)
            ->withService($session, Session::class)
            ->boot()
            ->get('test.mediator');

        $session->query('SELECT 1 / 0');
        try {
            $mediator->send(new InspectDecisionWithoutState('ok'));
            static::fail('Pending SQL failures must prevent a successful response.');
        } catch (\Ultra\Postgres\PostgresException $error) {
            static::assertSame('22012', $error->sqlState);
        }

        $session->query('SELECT 1 / 0');
        try {
            $mediator->send(new ShipDecisionOrderCommand('missing'));
            static::fail('The decision requires an existing order.');
        } catch (StateNotFoundException) {
            static::assertSame('ok', $mediator->send(new InspectDecisionWithoutState('ok')));
        }
    }

    public function test_a_mixed_round_reads_the_journal_and_grouped_roots_in_one_autocommit_pipeline(): void
    {
        $dsn = getenv('ULTRA_TEST_POSTGRES_DSN');
        if (false === $dsn || '' === $dsn) {
            static::markTestSkipped('Set ULTRA_TEST_POSTGRES_DSN to run PostgreSQL decisions.');
        }
        $db = new class(new \Ultra\Postgres\Connection($dsn)) extends SessionDecorator {
            public int $synchronizations = 0;
            /** @var list<int> */
            public array $outstanding = [];
            private int $pending = 0;

            public function synchronize(): void
            {
                ++$this->synchronizations;
                parent::synchronize();
            }

            public function query(string $sql, array $params = []): Future
            {
                $future = parent::query($sql, $params);
                $this->outstanding[] = ++$this->pending;
                $future->then(function (): void {
                    --$this->pending;
                });
                return $future;
            }
        };
        $prefix = PostgresTestSupport::uniquePrefix();
        $schema = new PostgresEventStoreQueryStreamsSchema($prefix);
        try {
            foreach ($schema->createStatements() as $sql) {
                $db->execute($sql)->await();
            }
            $db->execute('CREATE TEMP TABLE decision_orders(order_id text PRIMARY KEY, status text)')->await();
            $db->execute("INSERT INTO decision_orders VALUES ('one','paid'), ('two','sent')")->await();
            $journal = new EventStoreUnitOfWork(new PostgresEventStoreQueryStreams($db, $prefix));
            $journal->append([new \Ultra\EventStore\Event(
                'course.created',
                [
                    'courseId' => 'c',
                    'name' => 'Math',
                    'maxCapacity' => 1,
                ],
                ['course' => 'c'],
            )]);
            $container = $this
                ->application([
                    DecisionOrderState::class,
                    CourseCapacityState::class,
                    ReadOrderForCourse::class,
                    CompareCourseOrders::class,
                ], [CourseCreated::class])
                ->withBundle(new SchemaExtension(), new MappedTableExtension(), new StateStoreExtension())
                ->withClass(DecisionSchema::class)
                ->withService($db, Session::class)
                ->withService(new PostgresMappedTableAdapter($db), PostgresMappedTableAdapter::class)
                ->withAlias(MappedTableAdapter::class, PostgresMappedTableAdapter::class)
                ->withAlias('tables', MappedTableUnitOfWork::class)
                ->withService($journal, EventStoreUnitOfWork::class)
                ->withAlias(EventStore::class, EventStoreUnitOfWork::class)
                ->boot();
            $mediator = $container->get('test.mediator');
            $tables = $container->get('tables');
            static::assertSame('paid', $mediator->send(new ReadOrderForCourse('one', 'c')));
            static::assertFalse($tables->hasPendingChanges());
            static::assertSame(1, $db->synchronizations);
            static::assertSame(['sent', true, 'paid'], $mediator->send(new CompareCourseOrders('c', 'two', 'one')));
            static::assertSame(2, $db->synchronizations);
            static::assertSame([1, 2, 1, 2], $db->outstanding);
            static::assertFalse($db->transactions()->isTransactionActive());
            static::assertTrue($tables->hasPendingChanges());
            $db->execute("UPDATE decision_orders SET status = 'cancelled' WHERE order_id = 'one'")->await();
            $this->expectException(\Ultra\UnitOfWork\Exception\ConcurrencyException::class);
            $db->transactions()->transactional($tables->flush(...));
        } finally {
            foreach ($schema->dropStatements() as $sql) {
                $db->execute($sql)->await();
            }
        }
    }

    public function test_reader_injects_stored_and_event_sourced_states_in_signature_order(): void
    {
        $database = new InMemoryRowDatabase();
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'order', 'status' => 'paid']);
        $container = $this->application(
            [
                DecisionOrderState::class,
                CourseCapacityState::class,
                CreateCourseCommand::class,
                ReadOrderForCourse::class,
            ],
            [CourseCreated::class],
            $database,
        )->boot();
        $mediator = $container->get('test.mediator');
        $mediator->send(new CreateCourseCommand('course', 'Math', 12));

        static::assertSame('paid', $mediator->send(new ReadOrderForCourse('order', 'course')));
    }

    public function test_stored_states_bind_by_state_id_without_considering_the_bare_property(): void
    {
        $container = $this->storedApplication(ReadOrderByStateIdConvention::class)->boot();
        $database = $container->get(InMemoryRowDatabase::class);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'selected', 'status' => 'paid']);
        $database->seedRow('decision_orders', 'order_id', ['order_id' => 'other', 'status' => 'shipped']);

        static::assertSame(
            'paid',
            $container->get('test.mediator')->send(new ReadOrderByStateIdConvention('selected', 'other')),
        );
    }

    public function test_missing_required_stored_states_fail_before_the_decision(): void
    {
        $container = $this->storedApplication(ShipDecisionOrderCommand::class)->boot();
        try {
            $container->get('test.mediator')->send(new ShipDecisionOrderCommand('missing'));
            static::fail('A required state must exist.');
        } catch (StateNotFoundException) {
            static::assertFalse($container->get('test.state_tables')->hasPendingChanges());
        }
    }

    #[DataProvider('persistenceFamilies')]
    public function test_independent_compilations_keep_their_own_services_and_states_after_file_cleanup(string $family): void
    {
        $command = static fn(mixed $result): object => match ($family) {
            'events' => new InspectDecisionCourse('course', $result),
            'stored' => new InspectDecisionOrder('order', $result),
            'mixed' => new InspectMixedDecision('course', 'order', $result),
        };
        $firstEvent = new CourseCreated('course', 'First', 12);
        $firstState = new DecisionOrderState('order', 'first');
        $firstResult = match ($family) {
            'events' => $firstEvent,
            'stored' => $firstState,
            'mixed' => [$firstEvent, $firstState],
        };
        $first = $this
            ->inspectedApplication($family)
            ->withService(new DecisionEventBus(), EventBusInterface::class)
            ->boot();
        $firstMediator = $first->get('test.mediator');
        static::assertSame($firstResult, $firstMediator->send($command($firstResult)));
        $firstDirectory = $first->getParameter('kernel.build_dir');
        static::assertDirectoryExists($firstDirectory);
        self::removeGeneratedFiles($firstDirectory);
        static::assertDirectoryDoesNotExist($firstDirectory);

        $second = $this
            ->inspectedApplication($family)
            ->withService(new DecisionEventBus(), EventBusInterface::class)
            ->boot();
        $secondMediator = $second->get('test.mediator');
        static::assertNotSame($first->container(), $second->container());
        static::assertNotSame($firstMediator::class, $secondMediator::class);
        static::assertNotSame($first->get(DecisionService::class), $second->get(DecisionService::class));
        if ('stored' !== $family) {
            static::assertSame([], $second->get(InMemoryEventStore::class)->load(StreamQuery::all())->await()->events);
        }
        if ('events' !== $family) {
            static::assertNull($second->get('test.state_store')->load(DecisionOrderState::class, 'order')->await());
        }

        $secondEvent = new CourseCreated('course', 'Second', 24);
        $secondState = new DecisionOrderState('order', 'second');
        $secondResult = match ($family) {
            'events' => $secondEvent,
            'stored' => $secondState,
            'mixed' => [$secondEvent, $secondState],
        };
        static::assertSame($secondResult, $secondMediator->send($command($secondResult)));
        static::assertNull($firstMediator->send($command(null)));
        static::assertSame(2, $first->get(DecisionService::class)->calls);
        static::assertSame(1, $second->get(DecisionService::class)->calls);
        static::assertDirectoryDoesNotExist($firstDirectory);
        if ('stored' !== $family) {
            static::assertSame(
                ['First'],
                array_column(
                    array_column(
                        $first->get(InMemoryEventStore::class)->load(StreamQuery::all())->await()->events,
                        'payload',
                    ),
                    'name',
                ),
            );
            static::assertSame(
                ['Second'],
                array_column(
                    array_column(
                        $second->get(InMemoryEventStore::class)->load(StreamQuery::all())->await()->events,
                        'payload',
                    ),
                    'name',
                ),
            );
            static::assertSame([$firstEvent], $first->get(EventBusInterface::class)->events);
            static::assertSame([$secondEvent], $second->get(EventBusInterface::class)->events);
        }
        if ('events' !== $family) {
            static::assertEquals(
                $firstState,
                $first->get('test.state_store')->load(DecisionOrderState::class, 'order')->await(),
            );
            static::assertEquals(
                $secondState,
                $second->get('test.state_store')->load(DecisionOrderState::class, 'order')->await(),
            );
        }
    }

    public static function persistenceFamilies(): iterable
    {
        yield 'event-sourced' => ['events'];
        yield 'stored' => ['stored'];
        yield 'mixed' => ['mixed'];
    }
}
