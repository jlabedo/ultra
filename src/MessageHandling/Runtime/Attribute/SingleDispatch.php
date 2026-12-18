<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class SingleDispatch
{
    /**
     * @param \Closure(\ReflectionMethod, \ReflectionClass): ?RouteMatch $matcher Receives the handler method and the message type.
     */
    public function __construct(
        public \Closure $matcher,
        public string $noHandlerExceptionClass = \RuntimeException::class,
    ) {}
}
