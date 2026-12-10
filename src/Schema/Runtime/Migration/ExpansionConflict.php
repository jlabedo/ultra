<?php

declare(strict_types=1);

namespace Ultra\Schema\Migration;

/** @internal */
final class ExpansionConflict extends \LogicException
{
    /**
     * @param list<string> $conflicts
     * @param list<string> $authorizations
     */
    public function __construct(
        array $conflicts,
        public readonly array $authorizations,
    ) {
        parent::__construct(implode("\n", $conflicts));
    }
}
