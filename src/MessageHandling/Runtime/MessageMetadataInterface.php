<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

interface MessageMetadataInterface
{
    public function messageId(): string;

    public function correlationId(): string;

    public function causationId(): ?string;

    public function occurredAt(): \DateTimeImmutable;
}
