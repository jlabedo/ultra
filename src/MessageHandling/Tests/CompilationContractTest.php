<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use Ultra\Events\Attribute\Event;
use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Before;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\Exception\NoHandlerFound;
use Ultra\MessageHandling\Exception\UnknownEvent;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\ProceedResult;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\FarewellMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\GreetingMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\RecordedEvent;
use Ultra\MessageHandling_Compiler\Tests\Support\MessageHandlingCompilerTestCase;
use Ultra\MessageHandling_PostgresQueue\PostgresQueueStorage;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\MessageType;
use Ultra\Messages\Attribute\Query;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_Compiler')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class CompilationContractTest extends MessageHandlingCompilerTestCase
{
    public function test_a_service_dependency_cannot_be_mistaken_for_a_message(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No router matches');
        $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function handle(\stdClass $dependency): void {}
            })
            ->boot();
    }

    public function test_a_message_cannot_also_take_a_message_as_its_first_argument(): void
    {
        $message = new
            #[Command]
            class {
                #[Handles]
                public function handle(GreetingMessage $other): void {}
            };
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires a single message source');
        $this->ultraLight()->withClass($message::class)->boot();
    }

    public function test_a_message_cannot_be_both_a_query_and_a_command(): void
    {
        $message = new
            #[Command, Query]
            class {};
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('conflicting message kinds');
        $this->ultraLight()->withClass($message::class)->boot();
    }

    public function test_it_requires_around_advices_to_return_proceed_result_or_mixed(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches(
            '/Around advice "class@anonymous.*::execute" must declare return type "'
            . preg_quote(ProceedResult::class, '/')
            . '"\./',
        );

        $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function handle(GreetingMessage $message): string
                {
                    return $message->name;
                }
            })
            ->withService(new class {
                #[Around]
                public function execute(callable $proceed, object $message, MessageContext $context): string
                {
                    return $proceed()->value;
                }
            })
            ->boot();
    }

    public function test_it_requires_non_around_context_mutating_advices_to_return_patch_arrays(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageMatches(
            '/Before advice "class@anonymous.*::log" must declare no return type, "void", or return type "array" \(optionally nullable\)\./',
        );

        $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function handle(GreetingMessage $message): string
                {
                    return $message->name;
                }
            })
            ->withService(new class {
                #[Before]
                public function log(object $message, MessageContext $context): string
                {
                    return 'invalid';
                }
            })
            ->boot();
    }

    public function test_it_builds_independent_router_implementations_in_the_same_build_directory(): void
    {
        $firstMediator = $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function handle(GreetingMessage $message): string
                {
                    return 'First hello, ' . $message->name . '!';
                }
            })
            ->boot()
            ->mediator();

        $secondMediator = $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function handle(GreetingMessage $message): string
                {
                    return 'Second hello, ' . $message->name . '!';
                }
            })
            ->boot()
            ->mediator();

        static::assertSame('First hello, Alice!', $firstMediator->send(new GreetingMessage('Alice')));
        static::assertSame('Second hello, Bob!', $secondMediator->send(new GreetingMessage('Bob')));
    }

    public function test_an_async_route_cannot_be_shared_by_a_command_and_an_event_subscription(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Async route "greeting.send" is registered by both');

        $this
            ->ultraLight()
            ->withEventClass(RecordedEvent::class)
            ->withService(new class {
                #[Handles]
                #[Asynchronous('greeting.send')]
                public function send(GreetingMessage $message): void {}

                #[Handles]
                #[Asynchronous('greeting.send')]
                public function record(RecordedEvent $event): void {}
            })
            ->boot();
    }

    public function test_an_async_route_cannot_be_blank(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid async route');

        $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                #[Asynchronous(' ')]
                public function handle(GreetingMessage $message): void {}
            })
            ->boot();
    }

    /** @return iterable<string, array{list<class-string>, string}> */
    public static function invalidMessageTypes(): iterable
    {
        $required = 'Async route "greeting.log" requires exactly one non-empty persistent message name';
        yield 'missing' => [[UnnamedGreeting::class], $required];
        yield 'blank' => [[BlankGreeting::class], $required];
        yield 'conflicting declarations' => [[AmbiguousGreeting::class], $required];
        yield 'same name on different classes' => [
            [GreetingSent::class, GreetingCancelled::class],
            'Duplicate async message type "greeting"',
        ];
    }

    /** @param list<class-string> $classes */
    #[DataProvider('invalidMessageTypes')]
    public function test_persistent_routes_require_unambiguous_concrete_message_types(
        array $classes,
        string $reason,
    ): void {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($reason);

        $this
            ->ultraLight()
            ->withBundle(new PostgresQueueStorage())
            ->withEventClass(...$classes)
            ->withService(new class {
                #[Handles]
                #[Asynchronous('greeting.log')]
                public function log(GreetingEvent $event): void {}
            })
            ->boot();
    }

    public function test_a_command_needs_a_stable_name_for_persistent_delivery(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('requires exactly one non-empty persistent message name');
        $this
            ->ultraLight()
            ->withBundle(new PostgresQueueStorage())
            ->withService(new class {
                #[Handles]
                #[Asynchronous('greeting.send')]
                public function handle(GreetingMessage $command): void {}
            })
            ->boot();
    }

    public function test_missing_async_sender_channel_fails_during_compilation(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No async message sender is registered for channel "missing".');

        $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                #[Asynchronous('greeting.send', channel: 'missing')]
                public function handle(GreetingMessage $message): void {}
            })
            ->boot();
    }

    public function test_it_loads_identical_empty_routers_from_different_build_directories(): void
    {
        $first = $this
            ->ultraLight()
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_compiler_tests/empty-first')
            ->boot();
        $second = $this
            ->ultraLight()
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_compiler_tests/empty-second')
            ->boot();

        foreach ([$first, $second] as $application) {
            try {
                $application->mediator()->send(new GreetingMessage('unknown'));
                static::fail('An empty mediator must reject unknown messages.');
            } catch (NoHandlerFound $exception) {
                static::assertStringContainsString(GreetingMessage::class, $exception->getMessage());
            }

            try {
                $application->eventBus()->publish(new GreetingMessage('unknown'));
                static::fail('An empty event bus must reject unknown events.');
            } catch (UnknownEvent $exception) {
                static::assertStringContainsString(GreetingMessage::class, $exception->getMessage());
            }
        }
    }

    public function test_it_keeps_handler_services_independent_across_identical_compilations(): void
    {
        $handler = static fn(string $prefix): object => new class($prefix) {
            /** @var list<string> */
            public array $events = [];

            public function __construct(
                private string $prefix,
            ) {}

            #[Handles]
            public function greet(GreetingMessage $message): string
            {
                return $this->prefix . ' hello, ' . $message->name . '!';
            }

            #[Handles]
            public function farewell(FarewellMessage $message, MediatorInterface $mediator): string
            {
                return $mediator->send(new GreetingMessage($message->name));
            }

            #[Handles]
            public function record(RecordedEvent $event): void
            {
                $this->events[] = $this->prefix . ':' . $event->payload;
            }
        };
        $firstHandler = $handler('First');
        $secondHandler = $handler('Second');
        $application = $this->ultraLight()->withEventClass(RecordedEvent::class);
        $first = $application
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_compiler_tests/handlers-first')
            ->withService($firstHandler, 'greeting-handler')
            ->boot();
        $second = $application
            ->withBuildDir(dirname(__DIR__, 3) . '/var/message_handling_compiler_tests/handlers-second')
            ->withService($secondHandler, 'greeting-handler')
            ->boot();

        static::assertSame('First hello, Alice!', $first->mediator()->send(new GreetingMessage('Alice')));
        static::assertSame('Second hello, Bob!', $second->mediator()->send(new GreetingMessage('Bob')));
        static::assertSame('First hello, Carol!', $first->mediator()->send(new FarewellMessage('Carol')));
        static::assertSame('Second hello, Dan!', $second->mediator()->send(new FarewellMessage('Dan')));
        $first->eventBus()->publish(new RecordedEvent('first'));
        $second->eventBus()->publish(new RecordedEvent('second'));
        static::assertSame(['First:first'], $firstHandler->events);
        static::assertSame(['Second:second'], $secondHandler->events);
    }
}

interface GreetingEvent {}

final class UnnamedGreeting implements GreetingEvent {}

#[MessageType(' ')]
final class BlankGreeting implements GreetingEvent {}

#[Event('greeting')]
#[MessageType('other')]
final class AmbiguousGreeting implements GreetingEvent {}

#[Event('greeting')]
final class GreetingSent implements GreetingEvent {}

#[MessageType('greeting')]
final class GreetingCancelled implements GreetingEvent {}
