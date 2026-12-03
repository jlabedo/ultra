<?php

declare(strict_types=1);

namespace ComplianceExample\Refresh;

final readonly class SubjectBatchSize
{
    public function __construct(
        public int $value,
    ) {
        if ($value < 1 || PHP_INT_MAX === $value) {
            throw new \InvalidArgumentException('Subject batch size must be positive and leave room for a lookahead.');
        }
    }
}
