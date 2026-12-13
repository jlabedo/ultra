<?php

declare(strict_types=1);

namespace ComplianceExample\Refresh;

final readonly class SubjectEvidence
{
    public function __construct(
        public string $account,
        public string $subject,
    ) {}
}
