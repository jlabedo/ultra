<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling\Attribute;

use Ultra\MessageHandling\Attribute\Handles;

#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class Decision extends Handles {}
