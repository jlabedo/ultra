<?php

declare(strict_types=1);

namespace Ultra\MessageHandling_Compiler\Handler;

use Ultra\MessageHandling\MessageContext;
use Ultra\MessageHandling\MessageMetadata;
use Ultra\MessageHandling\MessageMetadataInterface;
use Ultra\MessageHandling_Compiler\HandlerDependencyExpressionResolverInterface;

final readonly class MessageContextDependencyResolver implements HandlerDependencyExpressionResolverInterface
{
    public function resolve(string $serviceId, string $contextVar): ?string
    {
        if (MessageContext::class === $serviceId) {
            return $contextVar;
        }

        $class = MessageMetadataInterface::class === $serviceId ? MessageMetadata::class : $serviceId;
        if (!is_a($class, MessageMetadata::class, true)) {
            return null;
        }
        if (!new \ReflectionClass($class)->isInstantiable()) {
            throw new \LogicException(sprintf('Message metadata class "%s" must be concrete.', $class));
        }

        return sprintf('new \\%s(%s)', $class, $contextVar);
    }

    public function requiredServiceIds(string $serviceId): array
    {
        return [];
    }
}
