<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler\Handler;

use Ultra\MessageHandling\Attribute\AdvicePhase;
use Ultra\MessageHandling\Attribute\Asynchronous;

final readonly class HandlerDescriptorFactory
{
    public function __construct(
        private AdviceCollector $adviceCollector,
    ) {}

    /** @param class-string $className */
    public function create(string $serviceId, string $className, \ReflectionMethod $method): HandlerDescriptor
    {
        $isSelfHandler = HandlerDescriptor::SELF_SERVICE_ID === $serviceId;
        $parameters = $this->parameterTypes($method);
        $messageClass = $isSelfHandler ? $className : array_shift($parameters);
        if (null === $messageClass) {
            throw new \LogicException(sprintf(
                '%s::%s requires a message as its first parameter.',
                $className,
                $method->name,
            ));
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

        return new HandlerDescriptor(
            serviceId: $serviceId,
            method: $method,
            depServiceIds: $parameters,
            advices: $advices,
            className: $className,
            returnsVoid: $this->returnsVoid($method),
            messageClass: $messageClass,
            async: $async,
        );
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
