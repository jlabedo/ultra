<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

readonly class MessageMetadata implements MessageMetadataInterface
{
    public const DATE_FORMAT = 'Y-m-d\TH:i:s.uP';

    final public function __construct(
        protected MessageContext $context,
    ) {}

    public function messageId(): string
    {
        return $this->requiredString(MessageContextKeys::MESSAGE_ID);
    }

    public function correlationId(): string
    {
        return $this->requiredString(MessageContextKeys::CORRELATION_ID);
    }

    public function causationId(): ?string
    {
        return null === $this->context->get(MessageContextKeys::CAUSATION_ID)
            ? null
            : $this->requiredString(MessageContextKeys::CAUSATION_ID);
    }

    public function occurredAt(): \DateTimeImmutable
    {
        $value = $this->requiredString(MessageContextKeys::OCCURRED_AT);
        $date = \DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $value);
        if (false === $date || $date->format(self::DATE_FORMAT) !== $value) {
            throw new \UnexpectedValueException('Expected occurred_at with microseconds and UTC offset.');
        }

        return $date;
    }

    protected function requiredString(string $key): string
    {
        $value = $this->context->get($key);
        if (!is_string($value) || '' === $value) {
            throw new \UnexpectedValueException(sprintf(
                'Expected a non-empty string for message context key "%s".',
                $key,
            ));
        }

        return $value;
    }
}
