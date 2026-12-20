<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Ultra\EventSourcedState\Tests\Example\Event\CourseCreated;
use Ultra\EventStore\InMemoryEventStore;
use Ultra\EventStore\StreamQuery;
use Ultra\MappedTable\InMemoryMappedTableAdapter;
use Ultra\MappedTable\InMemoryRowDatabase;
use Ultra\MappedTable\Symfony\MappedTableExtension;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\Schema\Symfony\SchemaExtension;
use Ultra\StatefulMessageHandling\Tests\Support\DecisionTestCase;

final class ContainerAssemblyTest extends DecisionTestCase
{
    #[DataProvider('families')]
    public function test_dumped_containers_assemble_each_available_persistence_family(string $family): void
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.build_dir', $this->buildDirectory());
        $builder->setAlias('test.mediator', \Ultra\MessageHandling\MediatorInterface::class)->setPublic(true);
        $builder->register(DecisionService::class, DecisionService::class);
        $builder->register(EventBusInterface::class, DecisionEventBus::class)->setSynthetic(true)->setPublic(true);
        $extensions = [
            new \Ultra\MessageHandling\MessageHandlingExtension(),
            $this->mapperExtension(),
            new \Ultra\StatefulMessageHandling\StatefulMessageHandlingExtension(),
        ];
        $classes = [];
        if ('stored' !== $family) {
            $classes = [CourseCreated::class, \Ultra\EventSourcedState\Tests\Example\State\CourseCapacityState::class];
            $builder->register(InMemoryEventStore::class, InMemoryEventStore::class)->setPublic(true);
            $builder->setAlias(\Ultra\EventStore\EventStore::class, InMemoryEventStore::class);
            $extensions[] = new \Ultra\Events\EventsExtension();
            $extensions[] = new \Ultra\EventSourcedState\EventSourcedStateExtension();
        }
        if ('events' !== $family) {
            $classes[] = DecisionOrderState::class;
            $classes[] = DecisionSchema::class;
            $builder->register(InMemoryRowDatabase::class, InMemoryRowDatabase::class)->setPublic(true);
            $builder
                ->register(InMemoryMappedTableAdapter::class, InMemoryMappedTableAdapter::class)
                ->setArguments([new Reference(InMemoryRowDatabase::class)]);
            $builder->setAlias(\Ultra\MappedTable\MappedTableAdapter::class, InMemoryMappedTableAdapter::class);
            $builder->setAlias('test.state_store', \Ultra\StateStore\StateStore::class)->setPublic(true);
            $extensions[] = new SchemaExtension();
            $extensions[] = new MappedTableExtension();
            $extensions[] = new \Ultra\StateStore_Bundle\StateStoreExtension();
        }
        $classes[] = match ($family) {
            'events' => InspectDecisionCourse::class,
            'stored' => InspectDecisionOrder::class,
            'mixed' => InspectMixedDecision::class,
        };
        if ('mixed' === $family) {
            $classes[] = InspectDecisionCourse::class;
            $classes[] = InspectDecisionOrder::class;
        }
        foreach ($classes as $class) {
            $builder->register($class, $class)->setAutoconfigured(true)->setAutowired(true);
        }
        foreach ($extensions as $extension) {
            $extension->build($builder);
        }
        $builder->compile();
        $class = 'StatefulContainer_' . bin2hex(random_bytes(8));
        $file = $builder->getParameter('kernel.build_dir') . '/container.php';
        file_put_contents($file, new PhpDumper($builder)->dump(['class' => $class]));
        require $file;
        $container = new $class();
        $bus = new DecisionEventBus();
        $container->set(EventBusInterface::class, $bus);
        $event = new CourseCreated('course', 'Math', 12);
        $state = new DecisionOrderState('order', 'paid');
        $command = match ($family) {
            'events' => new InspectDecisionCourse('course', $event),
            'stored' => new InspectDecisionOrder('order', $state),
            'mixed' => new InspectMixedDecision('course', 'order', [$event, $state]),
        };
        static::assertEquals(
            'mixed' === $family ? [$event, $state] : ('events' === $family ? $event : $state),
            $container->get('test.mediator')->send($command),
        );
        if ('stored' !== $family) {
            static::assertCount(
                1,
                $container->get(InMemoryEventStore::class)->load(StreamQuery::all())->await()->events,
            );
        }
        if ('events' !== $family) {
            static::assertEquals(
                $state,
                $container->get('test.state_store')->load(DecisionOrderState::class, 'order')->await(),
            );
        }
        if ('mixed' === $family) {
            $foreignState = new DecisionOrderState('foreign', 'ignored');
            static::assertSame(
                $foreignState,
                $container->get('test.mediator')->send(new InspectDecisionCourse('course', $foreignState)),
            );
            static::assertEquals(
                $foreignState,
                $container->get('test.state_store')->load(DecisionOrderState::class, 'foreign')->await(),
            );
            $foreignEvent = new CourseCreated('foreign', 'Published', 1);
            static::assertSame(
                $foreignEvent,
                $container->get('test.mediator')->send(new InspectDecisionOrder('order', $foreignEvent)),
            );
            static::assertSame([$event, $foreignEvent], $bus->events);
            static::assertCount(
                2,
                $container->get(InMemoryEventStore::class)->load(StreamQuery::all())->await()->events,
            );
        }
    }

    public static function families(): iterable
    {
        yield 'event-sourced only' => ['events'];
        yield 'stored only' => ['stored'];
        yield 'mixed' => ['mixed'];
    }
}
