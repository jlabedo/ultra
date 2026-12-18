<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler\Handler;

use Ultra\MessageHandling\Attribute\Asynchronous;

/**
 * Immutable description of a message handler for code generation.
 */
final readonly class HandlerDescriptor
{
    public const SELF_SERVICE_ID = '@self';

    /**
     * @param list<string>           $depServiceIds
     * @param list<AdviceDescriptor> $advices
     * @param class-string $messageClass
     */
    public function __construct(
        public string $serviceId,
        public \ReflectionMethod $method,
        public array $depServiceIds,
        public string $messageClass,
        public array $advices = [],
        public int $priority = 0,
        public string $className = '',
        public bool $returnsVoid = false,
        public ?Asynchronous $async = null,
    ) {}

    public function key(): string
    {
        $owner = self::SELF_SERVICE_ID === $this->serviceId ? $this->messageClass . '::@self' : $this->serviceId;

        return $owner . '::' . $this->method->name;
    }

    /** @param list<AdviceDescriptor> $advices */
    public function withAdvices(array $advices): self
    {
        return clone($this, [
            'advices' => $advices,
        ]);
    }

    public function withPriority(int $priority): self
    {
        return clone($this, [
            'priority' => $priority,
        ]);
    }
}
