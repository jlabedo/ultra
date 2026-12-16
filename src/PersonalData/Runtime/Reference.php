<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

use Ultra\Mapper\Attribute\AsValue;

/** @template-covariant T of array|object = array|object */
#[AsValue]
final readonly class Reference
{
    public function __construct(
        public string $id,
    ) {
        if (1 !== preg_match('/^p_[a-f0-9]{32}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid personal data reference.');
        }
    }

    /** @internal */
    public static function generate(): self
    {
        return new self('p_' . bin2hex(random_bytes(16)));
    }
}
