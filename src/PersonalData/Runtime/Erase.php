<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

final readonly class Erase
{
    public function __construct(
        public Subject $subject,
        public ?string $category = null,
    ) {}
}
