<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\TagNames;
use Ultra\MessageHandling_Compiler\Handler\HandlerDescriptor;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;

/** Validate Ultra's default declarations and index commands and queries for decision effects. */
final readonly class DefaultMessageDeclarations implements CompilerPassInterface
{
    public function __construct(
        private MessageRouterCompilerPass $routing,
    ) {}

    public function process(ContainerBuilder $container): void
    {
        $events = [];
        foreach ($container->findTaggedResourceIds(TagNames::EVENT) as $id => $_) {
            $event = $container->getReflectionClass($container->getDefinition($id)->getClass() ?? $id);
            assert(null !== $event, 'Registered events must be reflectable.');
            $events += array_fill_keys($event->getInterfaceNames(), true);
            do {
                $events[$event->name] = true;
            } while (false !== ($event = $event->getParentClass()));
        }

        $classes = [];
        foreach ($container->findTaggedResourceIds(TagNames::MESSAGE) as $id => $_) {
            $classes[$container->getDefinition($id)->getClass() ?? $id] = true;
        }
        foreach ($this->routing->handlers as $handler) {
            $classes[$handler->messageClass] = true;
            if (HandlerDescriptor::SELF_SERVICE_ID === $handler->serviceId && isset($handler->depServiceIds[0])) {
                $classes[$handler->depServiceIds[0]] = true;
            }
        }

        $kinds = [];
        foreach (array_keys($classes) as $class) {
            $reflection = $container->getReflectionClass($class);
            if (null === $reflection) {
                continue;
            }
            foreach ([Command::class, Query::class] as $kind) {
                if ([] === $reflection->getAttributes($kind)) {
                    continue;
                }
                if (isset($kinds[$class]) || isset($events[$class])) {
                    throw new \LogicException(sprintf('"%s" declares conflicting message kinds.', $class));
                }
                $kinds[$class] = $kind;
            }
        }

        $known = $kinds + $events;
        foreach ($this->routing->handlers as $handler) {
            if ([] === $handler->method->getAttributes(Handles::class, \ReflectionAttribute::IS_INSTANCEOF)) {
                continue;
            }

            if (HandlerDescriptor::SELF_SERVICE_ID === $handler->serviceId) {
                $first = $handler->depServiceIds[0] ?? null;
                if (null !== $first && isset($known[$first])) {
                    throw new \LogicException(sprintf(
                        '%s::%s requires a single message source.',
                        $handler->className,
                        $handler->method->name,
                    ));
                }
            }

            if (!isset($known[$handler->messageClass]) && !$this->routing->hasRoute($handler)) {
                throw new \LogicException(sprintf(
                    'No router matches %s::%s for "%s".',
                    $handler->className,
                    $handler->method->name,
                    $handler->messageClass,
                ));
            }
        }

        $container->setParameter(TagNames::MESSAGE_KINDS, $kinds);
    }
}
