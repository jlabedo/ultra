<?php

declare(strict_types=1);

namespace Ultra\MessageHandling;

use Ultra\MessageHandling\Attribute\Handles;
use Ultra\MessageHandling\Attribute\RouteMatch;
use Ultra\MessageHandling\Attribute\SingleDispatch;
use Ultra\MessageHandling\Exception\NoHandlerFound;
use Ultra\Messages\Attribute\Command;
use Ultra\Messages\Attribute\Query;

interface MediatorInterface
{
    #[SingleDispatch(matcher: static function (\ReflectionMethod $m, \ReflectionClass $message): ?RouteMatch {
        if ([] === $m->getAttributes(Handles::class, \ReflectionAttribute::IS_INSTANCEOF)) {
            return null;
        }

        return [] !== $message->getAttributes(Command::class) || [] !== $message->getAttributes(Query::class)
            ? RouteMatch::for()
            : null;
    }, noHandlerExceptionClass: NoHandlerFound::class)]
    public function send(object $message, array|MessageContext $context = []): mixed;
}
