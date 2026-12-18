<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler\Handler;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Ultra\MessageHandling\Attribute\AdvicePhase;
use Ultra\MessageHandling\Attribute\Asynchronous;
use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\TagNames;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;

final class HandlerDescriptorFactory
{
    /** @var array<class-string, Command::class|Query::class> */
    public private(set) array $messageKinds = [];

    /** @var array<string, true> Concrete events and their subscription types. */
    private array $events = [];

    /** @var array<string, HandlerDescriptor> Handlers that need a custom router to identify their message. */
    private array $unresolved = [];

    public function __construct(
        private readonly AdviceCollector $adviceCollector,
        private readonly ContainerBuilder $container,
    ) {
        foreach ($container->findTaggedResourceIds(TagNames::EVENT) as $id => $_) {
            $class = $container->getDefinition($id)->getClass() ?? $id;
            $event = $container->getReflectionClass($class);
            assert(null !== $event, 'Registered events must be reflectable.');
            $this->events += array_fill_keys($event->getInterfaceNames(), true);
            do {
                $this->events[$event->name] = true;
            } while (false !== ($event = $event->getParentClass()));
        }

        foreach ($container->findTaggedResourceIds(TagNames::MESSAGE) as $id => $_) {
            $class = $container->getDefinition($id)->getClass() ?? $id;
            assert(class_exists($class), 'Registered messages must be concrete classes.');
            $this->registerMessage($class);
        }
    }

    /** @param class-string $class */
    private function registerMessage(string $class): bool
    {
        if (isset($this->messageKinds[$class])) {
            return true;
        }

        $reflection = $this->container->getReflectionClass($class);
        if (null === $reflection) {
            return false;
        }
        foreach ([Command::class, Query::class] as $kind) {
            if ([] === $reflection->getAttributes($kind)) {
                continue;
            }
            if (isset($this->messageKinds[$class]) || isset($this->events[$class])) {
                throw new \LogicException(sprintf('"%s" declares conflicting message kinds.', $class));
            }
            $this->messageKinds[$class] = $kind;
        }

        return isset($this->messageKinds[$class]) || isset($this->events[$class]);
    }

    /** @param class-string $className */
    public function create(string $serviceId, string $className, \ReflectionMethod $method): HandlerDescriptor
    {
        $attributes = $method->getAttributes(Handles::class, \ReflectionAttribute::IS_INSTANCEOF);
        if (count($attributes) > 1) {
            throw new \LogicException(sprintf(
                '%s::%s declares multiple handler attributes.',
                $className,
                $method->name,
            ));
        }
        $isSelfHandler = HandlerDescriptor::SELF_SERVICE_ID === $serviceId;
        $parameters = $this->parameterTypes($method);
        $first = $parameters[0] ?? null;
        $hasMessage = null !== $first && $this->registerMessage($first);
        if ($isSelfHandler) {
            $this->registerMessage($className);
            if ([] !== $attributes && ($hasMessage || !isset($this->messageKinds[$className]))) {
                throw new \LogicException(sprintf(
                    '%s::%s requires a single message source.',
                    $className,
                    $method->name,
                ));
            }
            $messageClass = $className;
        } else {
            if (null === $first) {
                throw new \LogicException(sprintf(
                    '%s::%s requires a message as its first parameter.',
                    $className,
                    $method->name,
                ));
            }
            $messageClass = $first;
            array_shift($parameters);
        }

        $asyncAttrs = $method->getAttributes(Asynchronous::class);
        $async = [] === $asyncAttrs ? null : $asyncAttrs[0]->newInstance();

        // For sync handlers, Execute is the only phase (dispatch = execute).
        // For async handlers, we collect Execute-phase advices here;
        // Dispatch-phase advices are collected separately in the compiler pass.
        $context = new CompileTimeHandlerMatchContext(
            $method,
            $messageClass,
            null !== $async,
            $isSelfHandler,
            AdvicePhase::Execute,
        );
        $advices = $this->adviceCollector->collect($context);

        $handler = new HandlerDescriptor(
            serviceId: $serviceId,
            method: $method,
            depServiceIds: $parameters,
            advices: $advices,
            className: $className,
            returnsVoid: $this->returnsVoid($method),
            messageClass: $messageClass,
            async: $async,
        );
        if (!$isSelfHandler && !$hasMessage && [] !== $attributes) {
            $this->unresolved[$handler->key()] = $handler;
        }

        return $handler;
    }

    /** @param array<string, string> $generatedHandlers */
    public function validateRoutes(array $generatedHandlers): void
    {
        foreach (array_diff_key($this->unresolved, $generatedHandlers) as $handler) {
            throw new \LogicException(sprintf(
                'No router matches %s::%s for "%s".',
                $handler->className,
                $handler->method->name,
                $handler->messageClass,
            ));
        }
    }

    /**
     * @return list<class-string>
     */
    private function parameterTypes(\ReflectionMethod $method): array
    {
        $ids = [];
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                throw new \LogicException(sprintf(
                    'Parameter "$%s" of handler method "%s::%s" must have a non-builtin type.',
                    $param->getName(),
                    $method->getDeclaringClass()->getName(),
                    $method->getName(),
                ));
            }
            /** @var class-string $name */
            $name = $type->getName();
            $ids[] = $name;
        }

        return $ids;
    }

    private function returnsVoid(\ReflectionMethod $method): bool
    {
        $returnType = $method->getReturnType();

        return $returnType instanceof \ReflectionNamedType && 'void' === $returnType->getName();
    }
}
