<?php

declare(strict_types=1);

namespace Ultra\Events\Attribute;

use Ultra\Messages\Attribute\MessageType;

#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class Event extends MessageType {}
