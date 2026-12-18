<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Tests;

use PHPUnit\Framework\Attributes\CoversNamespace;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\Container\ContainerExtension;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\Attribute\MultiDispatch;
use Ultra\MessageHandling\Attribute\RouteMatch;
use Ultra\MessageHandling\Attribute\SingleDispatch;
use Ultra\MessageHandling\Exception\NoHandlerFound;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling_Compiler\MessageRouterCompilerPass;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\EmptyMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\FarewellMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\GreetingMessage;
use Ultra\MessageHandling_Compiler\Tests\Fixtures\SelfGreetingMessage;
use Ultra\MessageHandling_Compiler\Tests\Support\MessageHandlingCompilerTestCase;
use Ultra\Testing\UltraLight;

#[CoversNamespace('Ultra\\MessageHandling')]
#[CoversNamespace('Ultra\\MessageHandling_Compiler')]
#[CoversNamespace('Ultra\\MessageHandling_PostgresQueue')]
final class RoutingTest extends MessageHandlingCompilerTestCase
{
    public function test_a_standalone_router_can_define_its_own_self_handling_messages(): void
    {
        $app = new UltraLight()->withBundle(new class implements ContainerExtension {
            public function build(ContainerBuilder $container): void
            {
                $container->register(DocumentLookup::class)->addTag(TagNames::ROUTER)->setAbstract(true);
                $container->register(Excerpt::class)->addResourceTag(TagNames::SELF_HANDLER, ['method' => 'fetch']);
                $buildDir = $container->getParameter('kernel.build_dir');
                $container->addCompilerPass(new MessageRouterCompilerPass($buildDir));
            }
        })->boot();

        static::assertSame('intro', $app->get(DocumentLookup::class)->fetch(new Excerpt('intro')));
    }

    public function test_custom_routers_match_method_and_concrete_message_attributes_independently(): void
    {
        $handler = new class {
            public array $received = [];

            #[Handles]
            public function fetch(Report $report): string
            {
                return 'report';
            }

            #[Track]
            public function track(Document $document): void
            {
                $this->received[] = $document;
            }
        };
        $app = $this
            ->ultraLight()
            ->withService($handler, 'documents')
            ->withBundle(new class implements ContainerExtension {
                public function build(ContainerBuilder $container): void
                {
                    foreach ([DocumentLookup::class, DocumentFeed::class] as $router) {
                        $container->register($router)->addTag(TagNames::ROUTER)->setAbstract(true);
                    }
                    foreach ([Report::class, Draft::class] as $message) {
                        $container->register($message)->addResourceTag('document');
                    }
                    $container->getDefinition('documents')->addTag(TagNames::HANDLER, ['method' => 'track']);
                }
            })
            ->boot();

        $report = new Report();
        static::assertSame('report', $app->get(DocumentLookup::class)->fetch($report));
        $feed = $app->get(DocumentFeed::class);
        $feed->push(new Draft());
        $feed->push($report);
        static::assertSame([$report], $handler->received);

        $this->expectException(NoHandlerFound::class);
        $app->mediator()->send($report);
    }

    public function test_it_dispatches_registered_messages_and_returns_handler_results(): void
    {
        $mediator = $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function greet(GreetingMessage $message): string
                {
                    return 'Hello, ' . $message->name . '!';
                }

                #[Handles]
                public function farewell(FarewellMessage $message): string
                {
                    return 'Goodbye, ' . $message->name . '!';
                }
            })
            ->boot()
            ->mediator();

        static::assertSame('Hello, Alice!', $mediator->send(new GreetingMessage('Alice')));
        static::assertSame('Goodbye, Bob!', $mediator->send(new FarewellMessage('Bob')));
    }

    public function test_it_throws_when_no_handler_is_registered_for_the_message(): void
    {
        $mediator = $this
            ->ultraLight()
            ->withService(new class {
                #[Handles]
                public function greet(GreetingMessage $message): string
                {
                    return 'Hello, ' . $message->name . '!';
                }
            })
            ->boot()
            ->mediator();

        $this->expectException(NoHandlerFound::class);

        $mediator->send(new EmptyMessage());
    }

    public function test_it_supports_self_handlers_and_regular_handlers_in_the_same_router(): void
    {
        $mediator = $this
            ->ultraLight()
            ->withClass(SelfGreetingMessage::class)
            ->withService(new class {
                #[Handles]
                public function greet(GreetingMessage $message): string
                {
                    return 'Handler hello, ' . $message->name . '!';
                }
            })
            ->boot()
            ->mediator();

        static::assertSame('Handler hello, Alice!', $mediator->send(new GreetingMessage('Alice')));
        static::assertSame('Hello, Carol!', $mediator->send(new SelfGreetingMessage('Carol')));
    }

    public function test_event_publication_matches_interface_subscriptions_in_priority_order(): void
    {
        $listener = new class {
            /** @var list<string> */
            public array $entries = [];

            #[Handles(priority: 10)]
            public function zConcrete(PriorityEvent $event): void
            {
                $this->entries[] = 'zConcrete:' . $event->payload;
            }

            #[Handles(priority: 10)]
            public function aConcrete(PriorityEvent $event): void
            {
                $this->entries[] = 'aConcrete:' . $event->payload;
            }

            #[Handles(priority: 20)]
            public function generic(RoutedEvent $event): void
            {
                $this->entries[] = 'interface:' . $event->payload;
            }
        };
        $bus = $this
            ->ultraLight()
            ->withEventClass(PriorityEvent::class, UnobservedEvent::class)
            ->withService($listener, 'z-listener')
            ->withService(new class($listener) {
                public function __construct(
                    private object $listener,
                ) {}

                #[Handles(priority: 10)]
                public function external(PriorityEvent $event): void
                {
                    $this->listener->entries[] = 'external:' . $event->payload;
                }
            }, 'a-listener')
            ->boot()
            ->eventBus();
        $bus->publish(new PriorityEvent('stored'));
        $bus->publish(new UnobservedEvent());
        static::assertSame(
            ['interface:stored', 'external:stored', 'aConcrete:stored', 'zConcrete:stored'],
            $listener->entries,
        );
        $this->expectException(\Ultra\MessageHandling\Exception\UnknownEvent::class);
        $bus->publish(new GreetingMessage('unknown'));
    }
}

final class UnobservedEvent {}

interface RoutedEvent {}

final readonly class PriorityEvent implements RoutedEvent
{
    public function __construct(
        public string $payload,
    ) {}
}

#[\Attribute(\Attribute::TARGET_METHOD)]
final class Track {}

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Published {}

interface Document {}

#[Published]
final class Report implements Document {}

final class Draft implements Document {}

final readonly class Excerpt implements Document
{
    public function __construct(
        private string $text,
    ) {}

    #[Handles]
    public function fetch(): string
    {
        return $this->text;
    }
}

interface DocumentLookup
{
    #[SingleDispatch(matcher: static function (\ReflectionMethod $method, \ReflectionClass $message): ?RouteMatch {
        return 'fetch' === $method->name && $message->implementsInterface(Document::class) ? RouteMatch::for() : null;
    })]
    public function fetch(object $document, array|MessageContext $context = []): mixed;
}

interface DocumentFeed
{
    #[MultiDispatch(matcher: static function (\ReflectionMethod $method, \ReflectionClass $message): ?RouteMatch {
        return [] !== $method->getAttributes(Track::class) && [] !== $message->getAttributes(Published::class)
            ? RouteMatch::for()
            : null;
    }, messageTag: 'document')]
    public function push(object $document, array|MessageContext $context = []): void;
}
