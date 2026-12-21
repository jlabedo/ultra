<?php

declare(strict_types=1);

namespace Ultra\StatefulMessageHandling;

/** Delete by mapped identity without requiring the root to exist at flush. */
final readonly class DeleteIfPresent
{
    /**
     * @param class-string $stateClass
     * @param array<string, mixed> $scope
     */
    public function __construct(
        public string $stateClass,
        public int|string|object $id,
        public array $scope = [],
    ) {}
}
