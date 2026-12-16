<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

use Symfony\Component\Uid\UuidV7;
use Ultra\Mapper\Attribute\AsValue;

/** @template-covariant T of array|object = array|object */
#[AsValue]
final readonly class Reference
{
    public function __construct(
        public string $id,
    ) {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id)) {
            throw new \InvalidArgumentException('Expected a canonical UUIDv7 personal data reference.');
        }
    }

    /** @internal */
    public static function generate(): self
    {
        return new self(UuidV7::generate());
    }
}
