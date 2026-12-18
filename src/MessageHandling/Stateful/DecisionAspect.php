<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

use Ultra\Events\EventRegistryInterface;
use Ultra\EventStore\Event;
use Ultra\EventStore\EventStore;
use Ultra\Mapper\UltraNormalizer;
use Ultra\MessageHandling\Attribute\Around;
use Ultra\MessageHandling\Attribute\HandlerMatchContext;
use Ultra\MessageHandling\Attribute\MatchResult;
use Ultra\MessageHandling\EventBusInterface;
use Ultra\MessageHandling\MediatorInterface;
use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\MessageContextKeys;
use Ultra\MessageHandling\MessageContextPropagatorInterface;
use Ultra\MessageHandling\MessageMetadata;
use Ultra\MessageHandling\ProceedResult;
use Ultra\PersonalData\Erase;
use Ultra\PersonalData\PersonalData;
use Ultra\PersonalData\Record;
use Ultra\StatefulMessageHandling\Attribute\DecisionHandler;
use Ultra\Time\Instant;

/** @phpstan-import-type Plan from StateBindings */
final readonly class DecisionAspect
{
    public function __construct(
        private ?StoredDecisionStates $storedStates,
        private ?EventSourcedDecisionStates $eventSourcedStates,
        private ?EventRegistryInterface $eventRegistry,
        private MessageContextPropagatorInterface $contextPropagator,
        private ?EventBusInterface $eventBus,
        private ?EventStore $eventStore,
        private ?UltraNormalizer $normalizer,
        private ?MediatorInterface $mediator = null,
        private ?PersonalData $personalData = null,
    ) {}

    /**
     * @param array{eventSourced: ?Plan, stored: ?Plan} $config
     * @param callable(mixed ...): ProceedResult $proceed
     */
    #[Around(static function (HandlerMatchContext $ctx): ?MatchResult {
        if ([] === $ctx->method()->getAttributes(DecisionHandler::class)) {
            return null;
        }

        $eventSourced = EventSourcedDecisionStates::bindings($ctx);
        $stored = StoredDecisionStates::bindings($ctx);

        return MatchResult::apply(config: ['eventSourced' => $eventSourced, 'stored' => $stored], provides: [
            ...array_column($eventSourced['bindings'] ?? [], 'index'),
            ...array_column($stored['bindings'] ?? [], 'index'),
        ]);
    })]
    public function around(callable $proceed, object $message, MessageContext $context, array $config): ProceedResult
    {
        $states = [];
        $appendConditions = [];
        if (null !== $config['eventSourced']) {
            $eventSourced = $this->eventSourcedStates ?? throw new \LogicException(
                'Event-sourced decisions require an event store.',
            );
            [$states, $appendConditions] = $eventSourced->load($config['eventSourced'], $message);
        }
        if (null !== $config['stored']) {
            $stored = $this->storedStates ?? throw new \LogicException('Stored-state decisions require a state store.');
            $states = [...$states, ...$stored->load($config['stored'], $message)];
        }

        $result = $proceed(provided: $states);
        $returnedObjects = [];
        $personalEffects = [];
        $storedEvents = [];
        $dispatches = [];
        $registry = $this->eventRegistry;
        foreach (is_array($result->value) ? $result->value : [$result->value] as $effect) {
            if (!is_object($effect)) {
                continue;
            }

            if ($effect instanceof Record || $effect instanceof Erase) {
                $personalEffects[] = $effect;
                continue;
            }

            if ($effect instanceof Delete) {
                if (null === $this->storedStates) {
                    throw new \LogicException('Deleting returned states requires a state store.');
                }
                $returnedObjects[] = $effect;
                continue;
            }

            if ($effect instanceof Send) {
                if (null === $this->mediator) {
                    throw new \LogicException('Sending returned commands requires a mediator.');
                }
                $context = $this->contextPropagator->createChildContext(
                    $result->context->propagated(),
                    $effect->context,
                );
                $dispatches[] = [$effect, $context];
                continue;
            }

            $returnedObjects[] = $effect;
            if (null === $registry || null === ($name = $registry->getName($effect::class))) {
                continue;
            }
            if (null === $this->eventBus) {
                throw new \LogicException('Publishing returned events requires an event bus.');
            }

            $occurredAt = $registry->getOccurredAt($effect);
            $context = $this->contextPropagator->createChildContext(
                $result->context,
                null === $occurredAt
                    ? null
                    : MessageContext::fromArray([
                        MessageContextKeys::OCCURRED_AT => $occurredAt->format(MessageMetadata::DATE_FORMAT),
                    ]),
            );
            $domainIds = $registry->getDomainIdentifiers($effect);
            if ([] !== $domainIds) {
                $storedEvents[] = $this->toStoredEvent($effect, $name, $domainIds, $context);
            }
            $dispatches[] = [$effect, $context];
        }

        if ([] !== $storedEvents && null === $this->eventStore) {
            throw new \LogicException('Persisting returned events requires an event store.');
        }

        foreach ($personalEffects as $effect) {
            ($this->personalData ?? throw new \LogicException(
                'Returning Record or Erase requires PersonalData.',
            ))->apply($effect);
        }
        foreach ($returnedObjects as $effect) {
            $this->storedStates?->apply($effect);
        }
        if ([] !== $storedEvents) {
            $this->eventStore->append($storedEvents, ...$appendConditions);
        }
        foreach ($dispatches as [$effect, $context]) {
            if ($effect instanceof Send) {
                $this->mediator?->send($effect->command, $context);
            } else {
                $this->eventBus?->publish($effect, $context);
            }
        }

        return $result;
    }

    /** @param non-empty-array<string, string> $domainIds */
    private function toStoredEvent(object $event, string $name, array $domainIds, MessageContext $context): Event
    {
        $normalizer = $this->normalizer ?? throw new \LogicException(
            'Persisting returned events requires a normalizer.',
        );
        $payload = $normalizer->toScalar($event);
        if (!is_array($payload)) {
            throw new \LogicException(sprintf(
                'Event %s normalized payload must be an array, got %s.',
                $event::class,
                get_debug_type($payload),
            ));
        }

        return new Event(
            eventType: $name,
            payload: $payload,
            domainIds: $domainIds,
            occurredAt: Instant::fromDateTime(new MessageMetadata($context)->occurredAt()),
            metadata: $context->without(MessageContextKeys::OCCURRED_AT)->propagated()->all(),
        );
    }
}
