<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\Attribute\MultiDispatch;
use Ultra\MessageHandling\Attribute\RouteMatch;

interface EventBusInterface
{
    #[MultiDispatch(
        matcher: static function (\ReflectionMethod $m): ?RouteMatch {
            $attrs = $m->getAttributes(Handles::class, \ReflectionAttribute::IS_INSTANCEOF);
            if ([] === $attrs) {
                return null;
            }

            return RouteMatch::for(priority: $attrs[0]->newInstance()->priority);
        },
        messageTag: TagNames::EVENT,
        noHandlerExceptionClass: Exception\UnknownEvent::class,
    )]
    public function publish(object $event, array|MessageContext $context = []): void;
}
