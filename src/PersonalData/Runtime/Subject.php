<?php

declare(strict_types=1);

namespace Ultra\PersonalData;

final readonly class Subject
{
    public function __construct(
        public string $scope,
        public string $id,
    ) {
        if ('' === $scope || '' === $id) {
            throw new \InvalidArgumentException('A data subject needs a scope and an identifier.');
        }
    }

    /** @internal Stable across processes, even when either component contains separators. */
    public function key(): string
    {
        return json_encode([$this->scope, $this->id], JSON_THROW_ON_ERROR);
    }
}
