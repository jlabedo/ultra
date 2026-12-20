<?php

declare(strict_types=1);

namespace Ultra\Postgres;

/** Buffered rows with a single forward cursor. */
interface Rows
{
    public function fetchOne(): mixed;

    /** @return array<string, mixed>|false */
    public function fetchAssociative(): array|false;

    /** @return list<array<string, mixed>> */
    public function fetchAllAssociative(): array;

    /** @return list<list<mixed>> */
    public function fetchAllNumeric(): array;
}
