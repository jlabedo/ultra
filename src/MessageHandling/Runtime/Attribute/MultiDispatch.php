<?php

declare(strict_types=1);

namespace Ultra\MessageHandling\Attribute;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class MultiDispatch
{
    /**
     * @param \Closure(\ReflectionMethod, \ReflectionClass): ?RouteMatch $matcher Receives the handler method and the concrete tagged message.
     * @param string $messageTag Resource tag for concrete messages accepted by this router.
     */
    public function __construct(
        public \Closure $matcher,
        public string $messageTag,
        public string $noHandlerExceptionClass = \RuntimeException::class,
    ) {}
}
