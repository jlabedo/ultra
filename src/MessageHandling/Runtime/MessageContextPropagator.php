<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Symfony\Component\Uid\Uuid;
use Ultra\Time\ClockInterface;
use Ultra\Time\SystemClock;

final readonly class MessageContextPropagator implements MessageContextPropagatorInterface
{
    public function __construct(
        private ClockInterface $clock = new SystemClock(),
    ) {}

    public function normalizeContext(MessageContext $context): MessageContext
    {
        $messageId = $this->stringOrNull($context->get(MessageContextKeys::MESSAGE_ID)) ?? Uuid::v4()->toRfc4122();
        $correlationId = $this->stringOrNull($context->get(MessageContextKeys::CORRELATION_ID)) ?? $messageId;
        $occurredAt = $context->get(MessageContextKeys::OCCURRED_AT) ?? $this->clock->now()->format(
            MessageMetadata::DATE_FORMAT,
        );

        return $context
            ->with(MessageContextKeys::MESSAGE_ID, $messageId)
            ->with(MessageContextKeys::CORRELATION_ID, $correlationId)
            ->with(MessageContextKeys::OCCURRED_AT, $occurredAt);
    }

    public function createChildContext(MessageContext $parentContext, ?MessageContext $overrides = null): MessageContext
    {
        $parentId = $this->stringOrNull($parentContext->get(MessageContextKeys::MESSAGE_ID)) ?? Uuid::v4()->toRfc4122();
        $correlationId = $this->stringOrNull($parentContext->get(MessageContextKeys::CORRELATION_ID)) ?? $parentId;

        return $this->normalizeContext(
            $parentContext
                ->without(MessageContextKeys::OCCURRED_AT)
                ->with(MessageContextKeys::CORRELATION_ID, $correlationId)
                ->merge($overrides ?? [])
                ->without(MessageContextKeys::MESSAGE_ID)
                ->with(MessageContextKeys::CAUSATION_ID, $parentId),
        );
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && '' !== $value ? $value : null;
    }
}
