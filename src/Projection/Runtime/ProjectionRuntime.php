<?php

declare(strict_types=1);

namespace Ultra\Projection;

use Ultra\EventStore\Event;
use Ultra\Mapper\UltraNormalizer;
use Ultra\UnitOfWork\UnitOfWork;

final class ProjectionRuntime
{
    private bool $applying = false;
    private readonly ProjectionDefinition $definition;

    public function __construct(
        private readonly object $projection,
        private readonly UltraNormalizer $normalizer,
        ?ProjectionDefinition $definition = null,
        private readonly ?UnitOfWork $unitOfWork = null,
    ) {
        $this->definition = $definition ?? ProjectionDefinition::fromProjection($projection);
    }

    /** @param list<Event> $events */
    public function applyBatch(array $events): void
    {
        if ($this->applying) {
            throw new \LogicException(sprintf('Projection "%s" already has an active batch.', $this->projectionId()));
        }

        $this->applying = true;
        try {
            $apply = function () use ($events): void {
                foreach ($events as $event) {
                    $this->apply($event);
                }
                $this->flush();
            };
            if (null === $this->unitOfWork || $this->unitOfWork->isActive()) {
                $apply();
            } else {
                $this->unitOfWork->runInTransaction($apply);
            }
        } finally {
            $this->applying = false;
        }
    }

    public function projectionId(): string
    {
        return $this->definition->projectionId;
    }

    public function definition(): ProjectionDefinition
    {
        return $this->definition;
    }

    public function flush(): void
    {
        if (null === $this->definition->flushMethod) {
            return;
        }

        // @mago-expect analysis:string-member-selector
        $this->projection->{$this->definition->flushMethod}();
    }

    public function apply(Event $event): void
    {
        $handler = $this->definition->handlerFor($event);
        if (null === $handler) {
            return;
        }

        $deserialized = $this->normalizer->fromScalar($event->payload, $handler->eventClass);
        $method = $handler->method;
        if (null !== $handler->secondParameterType) {
            // @mago-expect analysis:string-member-selector
            $this->projection->{$method}(
                $deserialized,
                Event::class === $handler->secondParameterType ? $event : $event->metadata,
            );

            return;
        }

        // @mago-expect analysis:string-member-selector
        $this->projection->{$method}($deserialized);
    }
}
